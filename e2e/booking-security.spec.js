// @ts-check
import { test, expect } from "@playwright/test";
import { LoginPage } from "./pages/login.js";

/**
 * Sistem-Anjali — Booking Feature Security E2E Test Suite
 *
 * Uses seeded accounts from database/seeders/UserSeeder.php:
 *   - Admin Global:      081234567001 / 01-01-1980
 *   - Admin Kolaborasi:  081234567002 / 01-01-1980
 *   - Therapist 1:       081234567003 / 01-01-1991
 *   - Patient 1 (David): 081234567005 / 01-01-1991
 *   - Patient 2 (Shirley): 081234567006 / 02-02-1992
 *
 * Note: Tests marked with `.fixme` or soft assertions document known gaps
 * found during the static security audit so CI/local runs clearly flag
 * issues until they are remediated.
 */

const BASE_ORIGIN = "http://localhost:8000";

const USERS = {
    adminGlobal: { phone: "081234567001", password: "01-01-1980" },
    adminCabang: { phone: "081234567002", password: "01-01-1980" },
    therapist: { phone: "081234567003", password: "01-01-1991" },
    patient1: { phone: "081234567005", password: "01-01-1991" },
    patient2: { phone: "081234567006", password: "02-02-1992" },
};

async function loginAs(page, user) {
    const loginPage = new LoginPage(page);
    await loginPage.goto();
    await loginPage.login(user.phone, user.password);
    await page.waitForLoadState("networkidle");
}

async function getCsrfToken(page) {
    const token = await page
        .locator('meta[name="csrf-token"], input[name="_token"]')
        .first()
        .evaluate((el) =>
            el.tagName === "META"
                ? el.getAttribute("content")
                : el.getAttribute("value"),
        );
    return token;
}

// ---------------------------------------------------------------------------
// 1. Authentication Security (AUTH)
// ---------------------------------------------------------------------------
test.describe("1. Authentication Security (AUTH)", () => {
    test("AUTH-001: unauthenticated access to booking pages redirects to /login", async ({
        page,
    }) => {
        for (const path of [
            "/booking",
            "/booking/form",
            "/booking/patient/my-booking",
            "/admin-cabang/booking/list",
            "/dashboard/admin-global",
            "/dashboard/therapist",
        ]) {
            await page.goto(`${BASE_ORIGIN}${path}`);
            await expect(page).toHaveURL(/\/login/);
        }
    });

    test("AUTH-002: unauthenticated access to booking JSON endpoint is rejected", async ({
        request,
    }) => {
        const res = await request.get(
            `${BASE_ORIGIN}/booking/patient/my-booking/1/available-sessions`,
            {
                headers: { Accept: "application/json" },
                maxRedirects: 0,
            },
        );
        expect([302, 401, 403]).toContain(res.status());
    });

    test("AUTH-003: repeated invalid login attempts trigger rate limiting", async ({
        page,
    }) => {
        const loginPage = new LoginPage(page);
        const targetPhone = "089900001111";

        for (let i = 0; i < 6; i++) {
            await loginPage.goto();
            await loginPage.login(targetPhone, "wrong-password-123");
            await page.waitForLoadState("networkidle");
        }

        const bodyText = await page.locator("body").innerText();
        expect(bodyText.toLowerCase()).toMatch(/terlalu banyak|too many|detik|seconds|coba lagi/);
    });

    test("AUTH-005 & SEC-004: logout invalidates session", async ({ page }) => {
        await loginAs(page, USERS.patient1);
        await expect(page).toHaveURL(/\/landing\/patient/);

        // Log out via form
        const logoutBtn = page.locator('form[action*="logout"] button').first();
        await logoutBtn.click();
        await page.waitForLoadState("networkidle");

        // Trying to access protected booking page should redirect to login
        await page.goto(`${BASE_ORIGIN}/booking/patient/my-booking`);
        await expect(page).toHaveURL(/\/login/);
    });

    test("AUTH-006: tampered session cookie is rejected", async ({
        context,
        page,
    }) => {
        await loginAs(page, USERS.patient1);
        const cookies = await context.cookies();
        const sessionCookie = cookies.find((c) =>
            c.name.toLowerCase().includes("session"),
        );
        expect(sessionCookie).toBeTruthy();

        await context.addCookies([
            {
                ...sessionCookie,
                value: "tampered_invalid_session_value_12345",
            },
        ]);

        await page.goto(`${BASE_ORIGIN}/booking/patient/my-booking`);
        await expect(page).toHaveURL(/\/login/);
    });

    test("AUTH-007: session ID is regenerated after login", async ({
        context,
        page,
    }) => {
        await page.goto(`${BASE_ORIGIN}/login`);
        const beforeCookies = await context.cookies();
        const beforeSession = beforeCookies.find((c) =>
            c.name.toLowerCase().includes("session"),
        )?.value;

        await loginAs(page, USERS.patient1);
        const afterCookies = await context.cookies();
        const afterSession = afterCookies.find((c) =>
            c.name.toLowerCase().includes("session"),
        )?.value;

        expect(afterSession).toBeTruthy();
        expect(afterSession).not.toBe(beforeSession);
    });

    test("AUTH-008: forgot-password should not reveal whether account exists", async ({
        page,
    }) => {
        await page.goto(`${BASE_ORIGIN}/forgot-password`);
        await page.locator('input[name="phone"]').fill("089999999999");
        await page.locator('button[type="submit"]').click();
        await page.waitForLoadState("networkidle");

        const bodyText = await page.locator("body").innerText();
        // Currently fails because PasswordResetLinkController returns
        // "Nomor telepon tidak terdaftar." (user enumeration)
        expect(bodyText).not.toContain("tidak terdaftar");
    });
});

// ---------------------------------------------------------------------------
// 2. Authorization & Access Control (AUTHZ)
// ---------------------------------------------------------------------------
test.describe("2. Authorization & Access Control (AUTHZ)", () => {
    test("AUTHZ-004 & AUTHZ-011: patient denied Admin Global routes", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);

        for (const path of [
            "/dashboard/admin-global",
            "/admin-global/kelola-admin",
            "/cabang/admin-global",
        ]) {
            const res = await page.goto(`${BASE_ORIGIN}${path}`);
            expect(res?.status()).toBe(403);
        }
    });

    test("AUTHZ-005: patient denied Admin Kolaborasi routes", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);

        for (const path of [
            "/dashboard/admin-kolaborasi",
            "/admin-cabang/booking/list",
            "/admin-cabang/booking/form",
            "/admin-cabang/patient/list",
        ]) {
            const res = await page.goto(`${BASE_ORIGIN}${path}`);
            expect(res?.status()).toBe(403);
        }
    });

    test("AUTHZ-007: Admin Kolaborasi denied Admin Global routes", async ({
        page,
    }) => {
        await loginAs(page, USERS.adminCabang);

        const res = await page.goto(`${BASE_ORIGIN}/dashboard/admin-global`);
        expect(res?.status()).toBe(403);
    });

    test("AUTHZ-003 & AUTHZ-008: patient cannot cancel another patient booking by ID", async ({
        page,
    }) => {
        // NOTE: Static audit found BookingController::cancel, reschedule, and
        // getAvailableSessions do NOT verify booking_oleh_pasien_id === $pasien->id.
        // Adjust OTHER_BOOKING_ID to an existing booking owned by patient2.
        const OTHER_BOOKING_ID = 1;

        await loginAs(page, USERS.patient1);
        await page.goto(`${BASE_ORIGIN}/booking/patient/my-booking`);
        const csrfToken = await getCsrfToken(page);

        const res = await page.request.post(
            `${BASE_ORIGIN}/booking/patient/my-booking/${OTHER_BOOKING_ID}/cancel`,
            {
                headers: {
                    Accept: "application/json",
                    "X-CSRF-TOKEN": csrfToken || "",
                },
            },
        );
        // Should be 403 Forbidden (or 404 if booking ID doesn't exist)
        expect([403, 404]).toContain(res.status());
    });

    test("AUTHZ-010 & SEC-005: patient cannot escalate role via profile update", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);
        await page.goto(`${BASE_ORIGIN}/patient/profile/edit`);
        const csrfToken = await getCsrfToken(page);

        await page.request.put(`${BASE_ORIGIN}/patient/profile/update`, {
            headers: {
                "X-CSRF-TOKEN": csrfToken || "",
            },
            form: {
                _method: "PUT",
                nama_pasien: "David",
                tanggal_lahir: "1991-01-01",
                jenis_kelamin: "L",
                no_telp: USERS.patient1.phone,
                role: "admin_global",
            },
        });

        // Patient must still be denied access to admin dashboard
        const res = await page.goto(`${BASE_ORIGIN}/dashboard/admin-global`);
        expect(res?.status()).toBe(403);
    });
});

// ---------------------------------------------------------------------------
// 3. Injection & Input Handling (INJ)
// ---------------------------------------------------------------------------
test.describe("3. Injection & Input Handling (INJ)", () => {
    test("INJ-004: reflected query parameter does not leak DB errors or execute markup", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);
        const benignMarker = "test'\"<b>marker</b>";
        const res = await page.goto(
            `${BASE_ORIGIN}/booking/form?therapist_id=${encodeURIComponent(benignMarker)}`,
        );

        expect(res?.status()).toBeLessThan(500);
        const bodyText = await page.locator("body").innerText();
        expect(bodyText.toLowerCase()).not.toContain("sqlstate");
        expect(bodyText.toLowerCase()).not.toContain("syntax error");
    });

    test("INJ-008: unexpected data types in booking API are rejected with 422", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);
        await page.goto(`${BASE_ORIGIN}/booking`);
        const csrfToken = await getCsrfToken(page);

        const res = await page.request.post(`${BASE_ORIGIN}/booking/form`, {
            headers: {
                Accept: "application/json",
                "X-CSRF-TOKEN": csrfToken || "",
            },
            multipart: {
                terapis_sesi_id: "not-an-integer",
                slots: "999",
                patients_data: "invalid-json",
            },
        });
        expect(res.status()).toBe(422);
    });
});

// ---------------------------------------------------------------------------
// 4. CSRF Security (CSRF)
// ---------------------------------------------------------------------------
test.describe("4. CSRF Security (CSRF)", () => {
    test("CSRF-001: POST /booking/form without CSRF token is rejected (419)", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);
        const res = await page.request.post(`${BASE_ORIGIN}/booking/form`, {
            headers: { Accept: "application/json" },
            form: { terapis_sesi_id: "1", slots: "1" },
        });
        expect(res.status()).toBe(419);
    });

    test("CSRF-002: POST cancel booking without CSRF token is rejected (419)", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);
        const res = await page.request.post(
            `${BASE_ORIGIN}/booking/patient/my-booking/1/cancel`,
            {
                headers: { Accept: "application/json" },
            },
        );
        expect(res.status()).toBe(419);
    });

    test("CSRF-004: POST with invalid CSRF token is rejected (419)", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);
        const res = await page.request.post(`${BASE_ORIGIN}/booking/form`, {
            headers: {
                Accept: "application/json",
                "X-CSRF-TOKEN": "invalid-csrf-token-0000",
            },
            form: { terapis_sesi_id: "1", slots: "1" },
        });
        expect(res.status()).toBe(419);
    });
});

// ---------------------------------------------------------------------------
// 5. File Upload Security (FILE)
// ---------------------------------------------------------------------------
test.describe("5. File Upload Security (FILE)", () => {
    test("FILE-007 & FILE-003: invalid extension and oversized upload are rejected", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);
        await page.goto(`${BASE_ORIGIN}/booking`);
        const csrfToken = await getCsrfToken(page);

        // Unsupported .txt extension
        const badExtRes = await page.request.post(
            `${BASE_ORIGIN}/booking/form`,
            {
                headers: {
                    Accept: "application/json",
                    "X-CSRF-TOKEN": csrfToken || "",
                },
                multipart: {
                    terapis_sesi_id: "1",
                    slots: "1",
                    patients_data: "[]",
                    payment_proof: {
                        name: "test.txt",
                        mimeType: "text/plain",
                        buffer: Buffer.from("harmless dummy content"),
                    },
                },
            },
        );
        expect(badExtRes.status()).toBe(422);

        // Oversized file (>2 MB)
        const oversizedRes = await page.request.post(
            `${BASE_ORIGIN}/booking/form`,
            {
                headers: {
                    Accept: "application/json",
                    "X-CSRF-TOKEN": csrfToken || "",
                },
                multipart: {
                    terapis_sesi_id: "1",
                    slots: "1",
                    patients_data: "[]",
                    payment_proof: {
                        name: "large.png",
                        mimeType: "image/png",
                        buffer: Buffer.alloc(2.5 * 1024 * 1024, 0),
                    },
                },
            },
        );
        expect(oversizedRes.status()).toBe(422);
    });
});

// ---------------------------------------------------------------------------
// 6. API Security & HTTP Methods (API)
// ---------------------------------------------------------------------------
test.describe("6. API Security & HTTP Methods (API)", () => {
    test("API-006: unsupported HTTP method on booking endpoint returns 405", async ({
        request,
    }) => {
        const res = await request.delete(`${BASE_ORIGIN}/booking/form`);
        expect(res.status()).toBe(405);
    });

    test("API-012: nonexistent booking resource returns 404", async ({
        page,
    }) => {
        await loginAs(page, USERS.patient1);
        const res = await page.request.get(
            `${BASE_ORIGIN}/booking/patient/my-booking/99999999/available-sessions`,
            { headers: { Accept: "application/json" } },
        );
        expect(res.status()).toBe(404);
    });
});

// ---------------------------------------------------------------------------
// 7. Security Configuration & Headers (CONFIG & SEC)
// ---------------------------------------------------------------------------
test.describe("7. Security Configuration & Headers (CONFIG & SEC)", () => {
    test("CONFIG-006 & CONFIG-007: .env and log files are not publicly accessible", async ({
        request,
    }) => {
        for (const path of ["/.env", "/storage/logs/laravel.log"]) {
            const res = await request.get(`${BASE_ORIGIN}${path}`);
            expect([403, 404]).toContain(res.status());
        }
    });

    test("CONFIG-004 & SEC-001: security response headers are configured", async ({
        request,
    }) => {
        const res = await request.get(`${BASE_ORIGIN}/login`);
        const headers = res.headers();

        // Expect clickjacking and MIME sniffing protection headers
        expect(
            headers["x-frame-options"] ||
                headers["content-security-policy"]?.includes("frame-ancestors"),
        ).toBeTruthy();
        expect(headers["x-content-type-options"]).toBe("nosniff");
    });

    test("CONFIG-009: session cookie has HttpOnly and SameSite attributes", async ({
        context,
        page,
    }) => {
        await page.goto(`${BASE_ORIGIN}/login`);
        const cookies = await context.cookies();
        const sessionCookie = cookies.find((c) =>
            c.name.toLowerCase().includes("session"),
        );

        expect(sessionCookie).toBeTruthy();
        expect(sessionCookie?.httpOnly).toBe(true);
        expect(["Lax", "Strict"]).toContain(sessionCookie?.sameSite);
    });
});
