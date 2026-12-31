<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\BookingPatient;
use App\Models\Karyawan;
use App\Models\Kolaborasi;
use App\Models\Pasien;
use App\Models\TherapistSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\BookingRescheduleHistory;
use App\Models\TherapistReview;
use App\Services\ImageService;

class BookingController extends Controller
{
    public function index()
    {
        $allKolaborasis = Kolaborasi::all();

        $terapis = Karyawan::where('peran', 'Terapis')
            ->where('status_karyawan', 'Aktif')
            ->with([
                'kolaborasi',
                'layanans',
                'sessions' => function ($q) {
                    $q->where('tanggal_sesi', '>=', now()->toDateString())
                        ->where('status', 'terbuka') // Match your screenshot 'terbuka'
                        ->with('bookings.bookingPatients');
                },
            ])
            ->get();

        $uniqueCities = Kolaborasi::pluck('kota_kolaborasi')->unique()->sort();

        return view('pages.booking.patient.index', compact('terapis', 'allKolaborasis', 'uniqueCities'));
    }

    public function myBooking()
{
    $user = auth()->user();

    if (!$user || !$user->pasien) {
        abort(403, 'Akses ditolak. Anda bukan pasien.');
    }

    $patient = $user->pasien;

    // Fetch reviewed booking IDs to avoid N+1 query issue inside loop
    $reviewedBookingIds = TherapistReview::where('pasien_id', $patient->id)->pluck('booking_id')->toArray();

    $bookings = BookingPatient::where('pasien_id', $patient->id)
        ->with(['booking.session.therapist', 'booking.session.kolaborasi', 'layanan'])
        ->get()
        ->groupBy('booking_id');

    $mappedBookings = $bookings->map(function ($group) use ($reviewedBookingIds) {
        $bookingPatient = $group->first();
        $booking = $bookingPatient->booking;
        $session = $booking->session;
        $kolaborasi = $session->kolaborasi;
        $therapist = $session->therapist;

        // Collect all layanan names
        $layananNames = $group->pluck('layanan.nama')->filter()->implode(', ');

        $statusText = '';
        $statusColor = '';
        $statusKey = '';

        $patientStatus = $bookingPatient->status_pasien;
        $parentStatus = $booking->status;

        if ($patientStatus === 'sedang_berjalan' || $parentStatus === 'sedang_berjalan') {
            $statusText = 'Sesi Dimulai';
            $statusColor = 'bg-blue-100 text-blue-800';
            $statusKey = 'sedang_berjalan';
        } elseif ($parentStatus === 'rejected') {
            $statusText = 'Ditolak';
            $statusColor = 'bg-red-100 text-red-800';
            $statusKey = 'rejected';
        } elseif ($parentStatus === 'cancelled') {
            $statusText = 'Dibatalkan';
            $statusColor = 'bg-gray-100 text-gray-800';
            $statusKey = 'cancelled';
        } elseif ($patientStatus === 'selesai' || $parentStatus === 'completed') {
            $statusText = 'Selesai';
            $statusColor = 'bg-green-100 text-green-800';
            $statusKey = 'completed';
        } elseif ($parentStatus === 'approved') {
            $statusText = 'Disetujui';
            $statusColor = 'bg-green-100 text-green-800';
            $statusKey = 'approved';
        } else {
            $statusText = 'Menunggu Verifikasi';
            $statusColor = 'bg-yellow-100 text-yellow-800';
            $statusKey = 'pending';
        }

        $hour = (int) substr($session->waktu_mulai, 0, 2);

        if ($hour < 12) {
            $timeType = 'Pagi';
        } elseif ($hour < 16) {
            $timeType = 'Siang';
        } elseif ($hour < 18) {
            $timeType = 'Sore';
        } else {
            $timeType = 'Malam';
        }

        $formattedWaktu = Carbon::parse($session->tanggal_sesi)->translatedFormat('l, d F Y') . ' • ' . $timeType . ', ' . substr($session->waktu_mulai, 0, 5);

        $terapisFoto = $therapist->foto
            ? 'data:' . ($therapist->foto_mime ?? 'image/jpeg') . ';base64,' . $therapist->foto
            : asset('images/logo_anjali.jpg');

        return [
            'id_raw' => $bookingPatient->id,
            'id' => 'BK-' . str_pad($booking->id, 5, '0', STR_PAD_LEFT),
            'booking_id' => $booking->id,
            'status_text' => $statusText,
            'status_color' => $statusColor,
            'status_key' => $statusKey,
            'tipe' => $bookingPatient->tipe_sesi,
            'layanan' => $layananNames,
            'terapis' => $therapist->nama_karyawan ?? 'Unknown',
            'kolaborasi' => $kolaborasi->nama_kolaborasi ?? 'Unknown',
            'waktu' => $formattedWaktu,
            'bukti_transfer_url' => $booking->bukti_transfer_booking_path ? route('bukti-transfer.view', ['booking' => $booking->id]) : null,
            'alasan_status' => $booking->alasan_status,
            'batalkan_type' => $booking->batalkan_type,
            'terapis_foto' => $terapisFoto,
            'terapis_id' => $therapist->id,
            'is_reviewed' => in_array($booking->id, $reviewedBookingIds),
        ];
    })->values();

    return view('pages.booking.patient.my-booking.index', compact('mappedBookings'));
}

    public function storeReview(Request $request, Booking $booking)
    {
        $user = auth()->user();
        if (!$user || !$user->pasien) {
            return response()->json(['error' => 'Akses ditolak.'], 403);
        }
        $pasien = $user->pasien;

        // Check if the booking belongs to this patient
        if ($booking->booking_oleh_pasien_id !== $pasien->id) {
            return response()->json(['error' => 'Booking ini bukan milik Anda.'], 403);
        }

        // A session is reviewable if either:
        // 1. The parent booking status is 'completed' (all patients finished), OR
        // 2. This patient's individual session status is 'selesai' (their session is done)
        $patientFinished = BookingPatient::where('booking_id', $booking->id)
            ->where('pasien_id', $pasien->id)
            ->where('status_pasien', 'selesai')
            ->exists();

        if ($booking->status !== 'completed' && !$patientFinished) {
            return response()->json(['error' => 'Sesi belum selesai. Anda hanya dapat memberi ulasan untuk sesi yang sudah selesai.'], 422);
        }

        $existingReview = TherapistReview::where('booking_id', $booking->id)->exists();
        if ($existingReview) {
            return response()->json(['error' => 'Anda sudah memberikan ulasan untuk sesi ini.'], 422);
        }

        $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'deskripsi' => 'nullable|string|max:500',
        ]);

        $therapistId = $booking->session->terapis_id;

        DB::transaction(function () use ($booking, $pasien, $therapistId, $request) {
            TherapistReview::create([
                'booking_id' => $booking->id,
                'pasien_id' => $pasien->id,
                'terapis_id' => $therapistId,
                'rating' => $request->rating,
                'deskripsi' => $request->deskripsi,
            ]);

            // Recalculate average rating for this therapist
            $averageRating = TherapistReview::where('terapis_id', $therapistId)->avg('rating');

            // Find the latest review with a non-null description
            $latestReview = TherapistReview::where('terapis_id', $therapistId)
                ->whereNotNull('deskripsi')
                ->where('deskripsi', '!=', '')
                ->latest()
                ->first();

            Karyawan::where('id', $therapistId)->update([
                'nilai_review' => $averageRating,
                'deskripsi_review' => $latestReview ? $latestReview->deskripsi : null,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Ulasan Anda berhasil dikirim!'
        ]);
    }

    public function adminBookingListIndex(Request $request)
    {
        $user = auth()->user();
        if (!$user || !$user->karyawan) {
            abort(403, 'Akses ditolak. Anda bukan admin cabang.');
        }

        $kolaborasiId = $user->karyawan->kolaborasi_id;

        // Fetch bookings for the branch
        $bookings = Booking::whereHas('session', function ($query) use ($kolaborasiId) {
            $query->where('kolaborasi_id', $kolaborasiId);
        })
            ->with(['patient', 'bookingPatients.pasien', 'bookingPatients.layanan', 'session.therapist'])
            ->orderBy('id', 'asc')
            ->get();

        // Map bookings for Alpine.js
        $mappedBookings = $bookings->map(function ($booking) {
            $bookingPatients = $booking->bookingPatients;

            // Group by unique patient to determine Personal vs Group
            $uniquePatients = $bookingPatients->unique('pasien_id');
            $uniquePatientCount = $uniquePatients->count();

            $primaryPatient = $uniquePatients->first();
            $extraPatients = $uniquePatients->slice(1);

            return [
                'id_raw' => $booking->id,
                'id' => 'BK-' . str_pad($booking->id, 5, '0', STR_PAD_LEFT),
                'nama' => $primaryPatient->pasien->nama_pasien ?? ($booking->patient->nama_pasien ?? 'Unknown'),
                'status' => $booking->bukti_transfer_booking_path ? 'paid' : 'unpaid',
                'booking_status' => strtolower($booking->status) == 'disetujui' ? 'approved' : strtolower($booking->status),
                'tipe' => $uniquePatientCount > 1 ? 'Group' : 'Personal',
                'extra' => max(0, $uniquePatientCount - 1),
                'peserta' => $extraPatients
                    ->map(function ($bp) {
                        return $bp->pasien->nama_pasien ?? 'Pasien Tambahan';
                    })
                    ->values()
                    ->all(),
                'showPeserta' => false,
                'terapis' => $booking->session->therapist->nama_karyawan ?? 'Unknown',
                'waktu' => Carbon::parse($booking->session->tanggal_sesi)->translatedFormat('d F Y') . ' • ' . substr($booking->session->waktu_mulai, 0, 5),
                'bukti_transfer_url' => $booking->bukti_transfer_booking_path ? route('bukti-transfer.view', ['booking' => $booking->id]) : null,
                'alasan_status' => $booking->alasan_status,
                'batalkan_type' => $booking->batalkan_type,
            ];
        });

        // Calculate dynamic stats
        $pendingCount = Booking::where('status', 'pending')
            ->whereHas('session', function ($query) use ($kolaborasiId) {
                $query->where('kolaborasi_id', $kolaborasiId);
            })
            ->count();

        $totalTodayCount = BookingPatient::whereHas('booking', function ($q) use ($kolaborasiId) {
            $q->whereIn('status', ['pending', 'approved', 'completed'])->whereHas('session', function ($q2) use ($kolaborasiId) {
                $q2->where('kolaborasi_id', $kolaborasiId)->whereDate('tanggal_sesi', now()->toDateString());
            });
        })->count();

        return view('pages.booking.admin.index', compact('mappedBookings', 'pendingCount', 'totalTodayCount'));
    }

    public function accept(Booking $booking)
    {
        if ($booking->status !== 'pending') {
            return redirect()->back()->with('error', 'Booking ini sudah tidak berstatus pending.');
        }

        $user = auth()->user();
        if (!$user || !$user->karyawan) {
            abort(403);
        }

        $adminKolaborasiId = $user->karyawan->kolaborasi_id;
        $bookingKolaborasiId = $booking->session->kolaborasi_id;

        if ($adminKolaborasiId !== $bookingKolaborasiId) {
            abort(403, 'Akses ditolak. Booking ini bukan milik cabang Anda.');
        }

        $session = $booking->session;
        $confirmedUsed = $session->bookings
            ->whereIn('status', ['approved', 'completed'])
            ->sum(function ($b) {
                return $b->bookingPatients->unique('pasien_id')->count();
            });

        $bookingSlots = $booking->bookingPatients->unique('pasien_id')->count();

        if ($confirmedUsed + $bookingSlots > $session->kuota) {
            return redirect()->back()->with('error', 'Kapasitas kuota sesi terapis tidak mencukupi untuk menerima janji ini.');
        }

        DB::transaction(function () use ($booking, $user) {
            $booking->update([
                'status' => 'approved',
                'updated_at' => now(),
                'updated_by' => $user->id,
                'approved_at' => now(),
                'approved_by' => $user->id,
            ]);
        });

        // Keep status_pasien as 'menunggu' — patient stays confirmed for the session

        return redirect()->back()->with('success', 'Janji temu berhasil disetujui.');
    }

    public function reject(Booking $booking, Request $request)
    {
        if ($booking->status !== 'pending') {
            return redirect()->back()->with('error', 'Booking ini sudah tidak berstatus pending.');
        }

        $user = auth()->user();
        if (!$user || !$user->karyawan) {
            abort(403);
        }

        $adminKolaborasiId = $user->karyawan->kolaborasi_id;
        $bookingKolaborasiId = $booking->session->kolaborasi_id;

        if ($adminKolaborasiId !== $bookingKolaborasiId) {
            abort(403, 'Akses ditolak. Booking ini bukan milik cabang Anda.');
        }

        $request->validate([
            'alasan_status' => 'required|string|max:500',
        ]);

        DB::transaction(function () use ($booking, $request, $user) {
            $booking->update([
                'status' => 'rejected',
                'alasan_status' => $request->alasan_status,
                'updated_at' => now(),
                'updated_by' => $user->id,
                'rejected_at' => now(),
                'rejected_by' => $user->id,
            ]);

            $booking->bookingPatients()->update([
                'status_pasien' => 'dibatalkan',
            ]);
        });

        return redirect()->back()->with('success', 'Janji temu berhasil ditolak.');
    }

    public function cancelApproval(Booking $booking, Request $request)
    {
        if ($booking->status !== 'approved') {
            return redirect()->back()->with('error', 'Booking ini tidak berstatus disetujui.');
        }

        $user = auth()->user();
        if (!$user || !$user->karyawan) {
            abort(403);
        }

        $adminKolaborasiId = $user->karyawan->kolaborasi_id;
        $bookingKolaborasiId = $booking->session->kolaborasi_id;

        if ($adminKolaborasiId !== $bookingKolaborasiId) {
            abort(403, 'Akses ditolak. Booking ini bukan milik cabang Anda.');
        }

        $request->validate([
            'alasan_status' => 'required|string|max:500',
            'batalkan_type' => 'nullable|string|max:100',
        ]);

        DB::transaction(function () use ($booking, $request, $user) {
            $booking->update([
                'status' => 'cancelled',
                'alasan_status' => $request->alasan_status,
                'batalkan_type' => $request->batalkan_type,
                'updated_at' => now(),
                'updated_by' => $user->id,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
            ]);

            $booking->bookingPatients()->update([
                'status_pasien' => 'dibatalkan',
            ]);
        });

        return redirect()->back()->with('success', 'Janji temu berhasil dibatalkan.');
    }

    public function adminBookingForm(Request $request)
    {
        $therapists = Karyawan::where('peran', 'Terapis')
            ->where('status_karyawan', 'Aktif')
            ->with([
                'kolaborasi',
                'layanans',
                'sessions' => function ($query) {
                    $query->where('status', 'terbuka')->where('tanggal_sesi', '>=', now()->toDateString());
                },
            ])
            ->get()
            ->map(function ($t) {
                return [
                    'id' => $t->id,
                    'name' => $t->nama_karyawan,
                    'image' => $t->foto
                        ? 'data:' . ($t->foto_mime ?? 'image/jpeg') . ';base64,' . $t->foto
                        : asset('images/logo_anjali.jpg'),
                    'homecare_price' => (int) ($t->kolaborasi->homecare_harga ?? 0),
                    // Map layanan spesifik terapis ini
                    'services' => $t->layanans->map(function ($l) {
                        return [
                            'id' => $l->id,
                            'name' => $l->nama,
                            'price' => (int) $l->base_harga,
                            'homecare_price' => (int) $l->homecare_harga,
                            'discount' => (float) $l->diskon_persentase,
                            'desc' => $l->deskripsi ?: 'Layanan profesional.',
                        ];
                    }),
                    // Map sesi spesifik terapis ini
                    'sessions' => $t->sessions->map(function ($s) {
                        return [
                            'id' => $s->id,
                            'tanggal_sesi' => $s->tanggal_sesi,
                            'waktu_mulai' => substr($s->waktu_mulai, 0, 5),
                            'kuota_sisa' => (int) $s->remaining_capacity,
                            'used_capacity' => (int) $s->used_capacity,
                        ];
                    }),
                ];
            });

        $patients = Pasien::select('id', 'nama_pasien', 'pasien_public_id', 'tanggal_lahir', 'email', 'no_telp', 'poin_referral', 'kode_referral')
            ->orderBy('nama_pasien')
            ->get();

        $referralRewards = config('referral.rewards', []);

        return view('pages.booking.admin.form', compact('therapists', 'patients', 'referralRewards'));
    }

    public function create(Request $request)
    {
        $therapistId = $request->query('therapist_id');

        $therapist = null;
        if ($therapistId) {
            $therapist = Karyawan::with(['kolaborasi', 'layanans'])->find($therapistId);
        }

        if (!$therapist) {
            $therapist = Karyawan::where('peran', 'Terapis')
                ->where('status_karyawan', 'Aktif')
                ->with(['kolaborasi', 'layanans'])
                ->firstOrFail();
        }

        // Map layanans for Alpine.js
        $services = $therapist->layanans->map(function ($layanan) {
            return [
                'id' => $layanan->id,
                'name' => $layanan->nama,
                'price' => (int) $layanan->base_harga,
                'homecare_price' => (int) $layanan->homecare_harga,
                'discount' => (float) $layanan->diskon_persentase,
                'desc' => $layanan->deskripsi ?: 'Layanan profesional terapis.',
            ];
        });

        // Get available sessions
        $sessions = TherapistSession::where('terapis_id', $therapist->id)
            ->where('status', 'terbuka')
            ->where('tanggal_sesi', '>=', now()->toDateString())
            ->get()
            ->map(function ($sesi) {
                return [
                    'id' => $sesi->id,
                    'tanggal_sesi' => $sesi->tanggal_sesi,
                    'waktu_mulai' => substr($sesi->waktu_mulai, 0, 5),
                    'kuota_sisa' => (int) $sesi->remaining_capacity,
                    'used_capacity' => (int) $sesi->used_capacity,
                ];
            });

        // Minimize PII exposed to client-side booking form (no full phone/DOB dump)
        $patients = Pasien::select('id', 'nama_pasien', 'pasien_public_id')->orderBy('nama_pasien')->get();

        $currentUser = auth()->user();
        $currentPasien = $currentUser ? $currentUser->pasien : null;
        $userReferralCode = $currentPasien ? ($currentPasien->kode_referral ?? '') : '';
        $patientPoints = $currentPasien ? (int) ($currentPasien->poin_referral ?? 0) : 0;
        $referralRewards = config('referral.rewards', []);

        return view('pages.booking.patient.form', compact(
            'therapist',
            'services',
            'sessions',
            'patients',
            'userReferralCode',
            'patientPoints',
            'referralRewards'
        ));
    }

    public function quickRegisterPatient(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20|unique:users,phone|unique:pasiens,no_telp',
            'dob' => 'required|date',
        ]);

        try {
            return DB::transaction(function () use ($request) {
                // Create user account
                $user = User::create([
                    'name' => $request->name,
                    'phone' => $request->phone,
                    'password' => Hash::make($request->dob), // DOB as default password
                    'role' => UserRole::PATIENT,
                ]);

                $pasien = Pasien::create([
                    'user_id' => $user->id,
                    'nama_pasien' => $request->name,
                    'no_telp' => $request->phone,
                    'tanggal_lahir' => $request->dob,
                ]);

                return response()->json([
                    'pasien_id' => $pasien->id,
                    'nama_pasien' => $pasien->nama_pasien,
                    'pasien_public_id' => $pasien->pasien_public_id,
                    'tanggal_lahir' => $pasien->tanggal_lahir,
                ]);
            });
        } catch (\Illuminate\Database\QueryException|\PDOException $e) {
            Log::error('Database error in BookingController::quickRegisterPatient: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request_data' => $request->all(),
            ]);
            return response()->json(['error' => 'Gagal mendaftarkan pasien karena masalah sistem database.'], 500);
        } catch (\Exception $e) {
            Log::warning('Quick registration error in BookingController::quickRegisterPatient: ' . $e->getMessage());
            return response()->json(['error' => 'Gagal mendaftarkan pasien: ' . $e->getMessage()], 422);
        }
    }

    public function store(Request $request)
    {
        $request->validate([
            'terapis_sesi_id' => 'required|exists:terapis_sesi,id',
            'slots' => 'required|integer|min:1|max:5',
            'patients_data' => 'required|string',
            'payment_proof' => 'required|file|mimes:jpeg,png,jpg,webp,pdf|max:2048',
        ], [
            'payment_proof.max' => 'Ukuran file bukti pembayaran tidak boleh lebih dari 2 MB.',
            'payment_proof.uploaded' => 'Ukuran file bukti pembayaran melebihi batas maksimal 2 MB.',
        ]);

        $primaryUser = auth()->user();
        if (!$primaryUser) {
            return redirect()->back()->with('error', 'Silakan login terlebih dahulu.');
        }
        $primaryPasien = $primaryUser->pasien;

        $patientsData = json_decode($request->patients_data, true);
        $slotsRequired = (int) $request->slots;
        if (!is_array($patientsData) || empty($patientsData) || count($patientsData) !== $slotsRequired) {
            return redirect()->back()->with('error', 'Data pasien tidak valid atau tidak sesuai jumlah slot yang dipilih.');
        }

        // Pre-validate session exists, is open, not in the past, and services belong to its therapist
        $session = TherapistSession::with(['bookings.bookingPatients', 'therapist.layanans'])->findOrFail($request->terapis_sesi_id);
        if ($session->status !== 'terbuka' || $session->tanggal_sesi < now()->toDateString()) {
            return redirect()->back()->with('error', 'Sesi terapis tidak tersedia atau sudah lewat.');
        }
        $allowedLayananIds = $session->therapist ? $session->therapist->layanans->pluck('id')->all() : [];
        foreach ($patientsData as $slotData) {
            $slotServices = $slotData['services'] ?? [];
            if (empty($slotServices) || !is_array($slotServices)) {
                return redirect()->back()->with('error', 'Semua pasien harus memiliki minimal satu layanan.');
            }
            foreach ($slotServices as $lid) {
                if (!in_array((int) $lid, $allowedLayananIds, true)) {
                    return redirect()->back()->with('error', 'Layanan yang dipilih tidak tersedia untuk terapis ini.');
                }
            }
        }
        if ($primaryPasien) {
            $duplicateBooking = Booking::where('booking_oleh_pasien_id', $primaryPasien->id)
                ->where('terapis_sesi_id', $session->id)
                ->whereIn('status', ['pending', 'approved'])
                ->exists();
            if ($duplicateBooking) {
                return redirect()->back()->with('error', 'Anda sudah memiliki booking aktif untuk sesi ini.');
            }
        }
        if ($session->remaining_capacity < $slotsRequired) {
            return redirect()->back()->with('error', 'Kapasitas kuota sesi terapis tidak mencukupi untuk jumlah pasien yang dipilih (Kuota sisa: ' . $session->remaining_capacity . ').');
        }

        // Upload payment proof (compress & sanitize images, pass through PDFs)
        $path = null;
        $mime = null;
        if ($request->hasFile('payment_proof')) {
            $file = $request->file('payment_proof');
            $realMime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());

            if ($realMime === 'application/pdf') {
                // PDF: store as-is without image processing
                $path = base64_encode(file_get_contents($file->getRealPath()));
                $mime = 'application/pdf';
            } else {
                // Image: compress, sanitize, and convert to WebP
                $processed = ImageService::compressAndSanitize($file);
                $path = $processed['data'];
                $mime = $processed['mime'];
            }
        }
        
        // Handle referral reward redemption if selected
        $selectedRewardKey = $request->input('selected_reward');
        $rewardConfig = config("referral.rewards.{$selectedRewardKey}");
        $pointsToUse = 0;
        $discountReferral = 0;

        if ($rewardConfig && $primaryPasien) {
            $requiredPoints = (int) ($rewardConfig['points'] ?? 0);
            if (($primaryPasien->poin_referral ?? 0) < $requiredPoints) {
                return redirect()->back()->with('error', "Poin referral tidak mencukupi untuk reward {$rewardConfig['label']}. Dibutuhkan {$requiredPoints} poin.");
            }
            $pointsToUse = $requiredPoints;

            // Calculate primary patient's first service discount
            if (!empty($patientsData[0]['services'])) {
                $primaryServiceIds = $patientsData[0]['services'];
                $primaryServices = \App\Models\Layanan::whereIn('id', $primaryServiceIds)->get();
                $primaryServiceCost = 0;
                foreach ($primaryServices as $sv) {
                    $diskonLayanan = (float) $sv->diskon_persentase;
                    $hargaSetelahDiskonLayanan = (int) $sv->base_harga * (1 - ($diskonLayanan / 100));
                    $primaryServiceCost += $hargaSetelahDiskonLayanan;
                }

                $discountPercent = (float) ($rewardConfig['discount_percent'] ?? 0);
                $discountReferral = ($primaryServiceCost * ($discountPercent / 100));
            }
        }

        try {
            DB::transaction(function () use ($request, $primaryUser, $primaryPasien, $patientsData, $path, $mime, $selectedRewardKey, $pointsToUse, $discountReferral, $slotsRequired) {
                // Re-lock session row inside transaction to prevent capacity race conditions (TOCTOU)
                $lockedSession = TherapistSession::where('id', $request->terapis_sesi_id)
                    ->lockForUpdate()
                    ->with('bookings.bookingPatients')
                    ->firstOrFail();

                if ($lockedSession->status !== 'terbuka' || $lockedSession->tanggal_sesi < now()->toDateString()) {
                    throw new \Exception('Sesi terapis tidak tersedia atau sudah lewat.');
                }

                if ($lockedSession->remaining_capacity < $slotsRequired) {
                    throw new \Exception('Kapasitas kuota sesi terapis tidak mencukupi (Kuota sisa: ' . $lockedSession->remaining_capacity . ').');
                }

                $booking = Booking::create([
                    'booking_oleh_pasien_id' => $primaryPasien->id,
                    'terapis_sesi_id' => $request->terapis_sesi_id,
                    'status' => 'pending',
                    'reward_referral_type' => $selectedRewardKey,
                    'poin_referral_digunakan' => $pointsToUse,
                    'diskon_referral' => $discountReferral,
                    'bukti_transfer_booking_path' => $path,
                    'bukti_transfer_booking_mime' => $mime,
                ]);

                // Deduct points & create redemption record
                if ($pointsToUse > 0 && $primaryPasien) {
                    $primaryPasien->decrement('poin_referral', $pointsToUse);

                    \App\Models\ReferralRedemption::create([
                        'pasien_id' => $primaryPasien->id,
                        'booking_id' => $booking->id,
                        'reward_type' => $selectedRewardKey,
                        'points_used' => $pointsToUse,
                        'discount_amount' => $discountReferral,
                    ]);
                }

                foreach ($patientsData as $i => $slotData) {
                    $serviceIds = $slotData['services'] ?? [];

                    if (empty($serviceIds)) {
                        throw new \Exception('Semua pasien harus memiliki minimal satu layanan.');
                    }

                    if ($i === 0) {
                        // Slot 1 is always the logged-in user
                        $pasienId = $primaryPasien->id;
                    } else {
                        $type = $slotData['type'] ?? 'baru';

                        if ($type === 'terdaftar') {
                            // Registered patient — id is the actual pasien_id
                            $pasienId = (int) $slotData['id'];
                        } else {
                            // Guest ('baru') — create new user + pasien
                            $phone = !empty($slotData['phone']) ? $slotData['phone'] : $primaryUser->phone . '-' . ($i + 1) . '-' . Str::random(3);
                            $email = !empty($slotData['email']) ? $slotData['email'] : null;

                            // Phone uniqueness check
                            $existsUser = User::where('phone', $phone)->exists();
                            $existsPasien = Pasien::where('no_telp', $phone)->exists();
                            if ($existsUser || $existsPasien) {
                                throw new \Exception("Nomor telepon '" . $phone . "' sudah terdaftar.");
                            }
                            if ($email) {
                                $existsPasienEmail = Pasien::where('email', $email)->exists();
                                if ($existsPasienEmail) {
                                    throw new \Exception("Email '" . $email . "' sudah terdaftar.");
                                }
                            }

                            $newUser = User::create([
                                'name' => $slotData['name'] ?? 'Pasien Tambahan ' . ($i + 1),
                                'phone' => $phone,
                                'password' => Hash::make(!empty($slotData['dob']) ? Carbon::parse($slotData['dob'])->format('d-m-Y') : 'password123'),
                                'role' => UserRole::PATIENT,
                            ]);

                            $newPasien = Pasien::create([
                                'user_id' => $newUser->id,
                                'nama_pasien' => $slotData['name'] ?? 'Pasien Tambahan ' . ($i + 1),
                                'no_telp' => $phone,
                                'email' => $email,
                                'tanggal_lahir' => !empty($slotData['dob']) ? $slotData['dob'] : null,
                                'jenis_kelamin' => 'L',
                                'kode_referral' => Pasien::generateUniqueReferralCode(),
                                'created_by' => $primaryUser->id,
                                'updated_by' => $primaryUser->id,
                            ]);

                            $pasienId = $newPasien->id;

                            // Handle referral code for new patient
                            $referralCode = trim($slotData['referral_code'] ?? '');
                            if ($referralCode) {
                                $referer = Pasien::where('kode_referral', $referralCode)->first();
                                if ($referer && $referer->id !== $newPasien->id) {
                                    \App\Models\Referral::create([
                                        'referer_id' => $referer->id,
                                        'referee_id' => $newPasien->id,
                                    ]);
                                }
                            }
                        }
                    }

                    foreach ($serviceIds as $layananId) {
                        BookingPatient::create([
                            'booking_id' => $booking->id,
                            'pasien_id' => $pasienId,
                            'layanan_id' => $layananId,
                            'keluhan_pasien' => $slotData['complaint'] ?? null,
                            'status_pasien' => 'menunggu',
                        ]);
                    }
                }
            });

        } catch (\Illuminate\Database\QueryException|\PDOException $e) {
            unset($path);
            Log::error('Database error in BookingController::store: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'user_id' => $primaryUser->id ?? null,
                'request_data' => $request->except(['payment_proof']),
            ]);
            return redirect()->back()->with('error', 'Terjadi kesalahan pada sistem database saat memproses booking. Silakan coba beberapa saat lagi.');
        } catch (\Exception $e) {
            unset($path);
            Log::warning('Booking submission error in BookingController::store: ' . $e->getMessage());
            return redirect()->back()->with('error', $e->getMessage());
        }

        // Ensure absolutely NO heavy variables are appended here
        return redirect()->route('patient.booking.form-selesai')->with('success', 'Booking berhasil diajukan!');
    }

    public function adminBookingStore(Request $request)
    {
        $request->validate([
            'terapis_sesi_id' => 'required|exists:terapis_sesi,id',
            'slots' => 'required|integer|min:1|max:5',
            'patients_data' => 'required|string',
        ]);

        // Parse the patients_data JSON
        $patientsData = json_decode($request->patients_data, true);
        $slotsRequired = (int) $request->slots;

        if (!is_array($patientsData) || empty($patientsData) || count($patientsData) !== $slotsRequired) {
            return redirect()->back()->with('error', 'Data pasien tidak valid atau tidak sesuai jumlah slot.');
        }

        // Check session state, date, services, and capacity
        $session = TherapistSession::with(['bookings.bookingPatients', 'therapist.layanans'])->findOrFail($request->terapis_sesi_id);
        if ($session->status !== 'terbuka' || $session->tanggal_sesi < now()->toDateString()) {
            return redirect()->back()->with('error', 'Sesi terapis tidak tersedia atau sudah lewat.');
        }
        $allowedLayananIds = $session->therapist ? $session->therapist->layanans->pluck('id')->all() : [];
        foreach ($patientsData as $slotData) {
            $slotServices = $slotData['services'] ?? [];
            if (empty($slotServices) || !is_array($slotServices)) {
                return redirect()->back()->with('error', 'Semua pasien harus memiliki minimal satu layanan.');
            }
            foreach ($slotServices as $lid) {
                if (!in_array((int) $lid, $allowedLayananIds, true)) {
                    return redirect()->back()->with('error', 'Layanan yang dipilih tidak tersedia untuk terapis ini.');
                }
            }
        }
        if ($session->remaining_capacity < $slotsRequired) {
            return redirect()->back()->with('error', 'Kapasitas kuota sesi terapis tidak mencukupi untuk jumlah pasien yang dipilih (Kuota sisa: ' . $session->remaining_capacity . ').');
        }

        // Handle referral reward if selected by admin
        $selectedRewardKey = $request->input('selected_reward');
        $rewardConfig = config("referral.rewards.{$selectedRewardKey}");
        $pointsToUse = 0;
        $discountReferral = 0;
        $primaryPasienModel = null;

        if ($rewardConfig && !empty($patientsData[0]['id'])) {
            $primaryPasienModel = Pasien::find($patientsData[0]['id']);
            if ($primaryPasienModel) {
                $requiredPoints = (int) ($rewardConfig['points'] ?? 0);
                if (($primaryPasienModel->poin_referral ?? 0) < $requiredPoints) {
                    return redirect()->back()->with('error', "Poin referral pasien tidak mencukupi untuk reward {$rewardConfig['label']}.");
                }
                $pointsToUse = $requiredPoints;

                if (!empty($patientsData[0]['services'])) {
                    $primaryServiceIds = $patientsData[0]['services'];
                    $primaryServices = \App\Models\Layanan::whereIn('id', $primaryServiceIds)->get();
                    $primaryServiceCost = 0;
                    foreach ($primaryServices as $sv) {
                        $diskonLayanan = (float) $sv->diskon_persentase;
                        $hargaSetelahDiskonLayanan = (int) $sv->base_harga * (1 - ($diskonLayanan / 100));
                        $primaryServiceCost += $hargaSetelahDiskonLayanan;
                    }
                    $discountPercent = (float) ($rewardConfig['discount_percent'] ?? 0);
                    $discountReferral = ($primaryServiceCost * ($discountPercent / 100));
                }
            }
        }

        try {
            DB::transaction(function () use ($request, $patientsData, $selectedRewardKey, $pointsToUse, $discountReferral, $primaryPasienModel, $slotsRequired) {
                $lockedSession = TherapistSession::where('id', $request->terapis_sesi_id)
                    ->lockForUpdate()
                    ->with('bookings.bookingPatients')
                    ->firstOrFail();

                if ($lockedSession->status !== 'terbuka' || $lockedSession->tanggal_sesi < now()->toDateString()) {
                    throw new \Exception('Sesi terapis tidak tersedia atau sudah lewat.');
                }

                if ($lockedSession->remaining_capacity < $slotsRequired) {
                    throw new \Exception('Kapasitas kuota sesi terapis tidak mencukupi (Kuota sisa: ' . $lockedSession->remaining_capacity . ').');
                }

                $adminUserId = auth()->id();

                // Create the booking (no payment proof for admin — direct confirm or pending)
                $booking = Booking::create([
                    'booking_oleh_pasien_id' => $primaryPasienModel ? $primaryPasienModel->id : null,
                    'terapis_sesi_id' => $request->terapis_sesi_id,
                    'status' => 'approved', // admin bookings skip payment verification
                    'booking_oleh_karyawan_id' => $adminUserId,
                    'reward_referral_type' => $selectedRewardKey,
                    'poin_referral_digunakan' => $pointsToUse,
                    'diskon_referral' => $discountReferral,
                    'approved_at' => now(),
                    'approved_by' => $adminUserId,
                ]);

                if ($pointsToUse > 0 && $primaryPasienModel) {
                    $primaryPasienModel->decrement('poin_referral', $pointsToUse);

                    \App\Models\ReferralRedemption::create([
                        'pasien_id' => $primaryPasienModel->id,
                        'booking_id' => $booking->id,
                        'reward_type' => $selectedRewardKey,
                        'points_used' => $pointsToUse,
                        'discount_amount' => $discountReferral,
                    ]);
                }

                foreach ($patientsData as $i => $slotData) {
                    $serviceIds = $slotData['services'] ?? [];

                    // Each patient must have at least one service
                    if (empty($serviceIds)) {
                        throw new \Exception('Semua pasien harus memiliki minimal satu layanan.');
                    }

                    $pasienId = null;

                    if ($slotData['type'] === 'terdaftar' && !empty($slotData['id'])) {
                        // Existing registered patient
                        $pasienId = $slotData['id'];
                    } else {
                        // New patient — create user + pasien record
                        $phone = $slotData['phone'] ?? 'admin-' . Str::random(6);
                        $email = !empty($slotData['email']) ? $slotData['email'] : null;

                        // Phone uniqueness check
                        $existsUser = User::where('phone', $phone)->exists();
                        $existsPasien = Pasien::where('no_telp', $phone)->exists();
                        if ($existsUser || $existsPasien) {
                            throw new \Exception("Nomor telepon '" . $phone . "' sudah terdaftar.");
                        }
                        if ($email) {
                            $existsPasienEmail = Pasien::where('email', $email)->exists();
                            if ($existsPasienEmail) {
                                throw new \Exception("Email '" . $email . "' sudah terdaftar.");
                            }
                        }

                        $newUser = User::create([
                            'name' => $slotData['name'] ?? 'Pasien Baru',
                            'phone' => $phone,
                            'password' => Hash::make(Carbon::parse($slotData['dob'])->format('d-m-Y')),
                            'role' => UserRole::PATIENT,
                        ]);

                        $newPasien = Pasien::create([
                            'user_id' => $newUser->id,
                            'nama_pasien' => $slotData['name'] ?? 'Pasien Baru',
                            'no_telp' => $phone,
                            'email' => $email,
                            'tanggal_lahir' => !empty($slotData['dob']) ? $slotData['dob'] : null,
                            'kode_referral' => Pasien::generateUniqueReferralCode(),
                        ]);

                        $pasienId = $newPasien->id;

                        // Handle referral code for new patient created by admin
                        $referralCode = trim($slotData['referral_code'] ?? '');
                        if ($referralCode) {
                            $referer = Pasien::where('kode_referral', $referralCode)->first();
                            if ($referer && $referer->id !== $newPasien->id) {
                                \App\Models\Referral::create([
                                    'referer_id' => $referer->id,
                                    'referee_id' => $newPasien->id,
                                ]);
                            }
                        }
                    }

                    // Create one BookingPatient row per service per patient
                    foreach ($serviceIds as $layananId) {
                        BookingPatient::create([
                            'booking_id' => $booking->id,
                            'pasien_id' => $pasienId,
                            'layanan_id' => $layananId,
                            'keluhan_pasien' => $slotData['complaint'] ?? null,
                            'status_pasien' => 'menunggu',
                        ]);
                    }
                }
            });
        } catch (\Illuminate\Database\QueryException|\PDOException $e) {
            Log::error('Database error in BookingController::adminBookingStore: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'admin_id' => $request->admin_id ?? auth()->id(),
                'request_data' => $request->all(),
            ]);
            return redirect()->back()->with('error', 'Terjadi kesalahan sistem database saat menyimpan booking. Silakan coba beberapa saat lagi.');
        } catch (\Exception $e) {
            Log::warning('Booking submission error in BookingController::adminBookingStore: ' . $e->getMessage());
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.booking.form-selesai')->with('success', 'Booking berhasil dibuat.');
    }

    public function getAvailableSessions(Booking $booking)
    {
        $user = auth()->user();
        if (!$user || !$user->pasien || $booking->booking_oleh_pasien_id !== $user->pasien->id) {
            return response()->json(['error' => 'Akses ditolak. Booking ini bukan milik Anda.'], 403);
        }

        $therapistId = $booking->session->terapis_id;
        $bookingPatientsCount = $booking->bookingPatients->unique('pasien_id')->count();

        $sessions = TherapistSession::where('terapis_id', $therapistId)
            ->where('status', 'terbuka')
            ->where('tanggal_sesi', '>=', now()->toDateString())
            ->get()
            ->filter(function ($session) use ($booking, $bookingPatientsCount) {
                if ($session->id === $booking->terapis_sesi_id) {
                    return false;
                }
                return $session->remaining_capacity >= $bookingPatientsCount;
            })
            ->map(function ($session) {
                $dateFormatted = Carbon::parse($session->tanggal_sesi)->locale('id')->translatedFormat('l j F');
                return [
                    'id' => $session->id,
                    'tanggal_formatted' => $dateFormatted,
                    'waktu_mulai' => substr($session->waktu_mulai, 0, 5),
                    'remaining_capacity' => $session->remaining_capacity,
                ];
            })
            ->values();

        return response()->json($sessions);
    }

    public function reschedule(Request $request, Booking $booking)
    {
        $user = auth()->user();
        if (!$user || !$user->pasien || $booking->booking_oleh_pasien_id !== $user->pasien->id) {
            return response()->json(['error' => 'Akses ditolak. Booking ini bukan milik Anda.'], 403);
        }

        $request->validate([
            'new_sesi_id' => 'required|exists:terapis_sesi,id',
        ]);

        $newSesiId = $request->new_sesi_id;
        $bookingPatientsCount = $booking->bookingPatients->unique('pasien_id')->count();

        try {
            DB::transaction(function () use ($booking, $newSesiId, $bookingPatientsCount) {
                $newSession = TherapistSession::where('id', $newSesiId)
                    ->lockForUpdate()
                    ->with('bookings.bookingPatients')
                    ->firstOrFail();

                if ($newSession->status !== 'terbuka' || $newSession->remaining_capacity < $bookingPatientsCount || $newSession->tanggal_sesi < now()->toDateString() || $newSession->terapis_id !== $booking->session->terapis_id) {
                    throw new \InvalidArgumentException('Sesi tidak tersedia atau kapasitas penuh.');
                }

                BookingRescheduleHistory::create([
                    'booking_id' => $booking->id,
                    'old_terapis_sesi_id' => $booking->terapis_sesi_id,
                    'new_terapis_sesi_id' => $newSesiId,
                    'changed_by' => auth()->id(),
                ]);

                $booking->update([
                    'terapis_sesi_id' => $newSesiId
                ]);
            });
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Jadwal berhasil diperbarui'
        ]);
    }

    public function cancel(Booking $booking)
    {
        $user = auth()->user();
        if (!$user || !$user->pasien || $booking->booking_oleh_pasien_id !== $user->pasien->id) {
            return response()->json(['error' => 'Akses ditolak. Booking ini bukan milik Anda.'], 403);
        }

        if (!in_array($booking->status, ['pending', 'approved'])) {
            return response()->json(['error' => 'Booking tidak dapat dibatalkan.'], 422);
        }

        DB::transaction(function () use ($booking) {
            $booking->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => auth()->id(),
                'alasan_status' => 'Dibatalkan oleh pasien',
            ]);

            $booking->bookingPatients()->update([
                'status_pasien' => 'dibatalkan',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Booking berhasil dibatalkan.'
        ]);
    }

    public function viewBuktiTransfer(Booking $booking)
    {
        $user = auth()->user();
        if (!$user) {
            abort(403, 'Akses ditolak. Silakan login terlebih dahulu.');
        }

        // Enforce authorization: owning patient, same-branch admin_kolaborasi, or admin_global
        $isOwnerPatient = $user->role === UserRole::PATIENT
            && $user->pasien
            && (
                $booking->booking_oleh_pasien_id === $user->pasien->id
                || $booking->bookingPatients()->where('pasien_id', $user->pasien->id)->exists()
            );

        $isBranchAdmin = $user->role === UserRole::ADMIN_KOLABORASI
            && $user->karyawan
            && $booking->session
            && $user->karyawan->kolaborasi_id === $booking->session->kolaborasi_id;

        $isGlobalAdmin = $user->role === UserRole::ADMIN_GLOBAL;

        if (!$isOwnerPatient && !$isBranchAdmin && !$isGlobalAdmin) {
            abort(403, 'Akses ditolak. Anda tidak memiliki izin melihat bukti transfer ini.');
        }

        if (!$booking->bukti_transfer_booking_path) {
            abort(404, 'File bukti transfer tidak ditemukan.');
        }

        // Try reading as file path first (backward compatibility, prevent path traversal)
        $rawPath = $booking->bukti_transfer_booking_path;
        $isSafeRelativePath = !str_contains($rawPath, '..') && strlen($rawPath) < 255 && !str_contains($rawPath, "\0");
        $filePath = $isSafeRelativePath ? storage_path('app/public/' . ltrim($rawPath, '/\\')) : '';
        if ($isSafeRelativePath && file_exists($filePath) && is_file($filePath)) {
            $file = file_get_contents($filePath);
            $type = mime_content_type($filePath);
        } else {
            // Assume it's a base64 encoded string stored in DB
            $file = base64_decode($rawPath);
            $type = $booking->bukti_transfer_booking_mime ?? 'image/jpeg';
        }

        return response($file, 200)
            ->header("Content-Type", $type)
            ->header("X-Content-Type-Options", "nosniff");
    }
}
