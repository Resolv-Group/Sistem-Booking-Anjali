export class RegisterPage {
    constructor(page) {
        this.page = page;
        this.heading = page.getByRole("heading", { name: "Buat Akun Baru" });
        this.namaTextBox = page.locator('input[name="name"]');
        this.teleponTextBox = page.locator('input[name="phone"]');
        this.tanggalLahirTextBox = page.locator('input[name="tanggal_lahir"]');

        // Custom Alpine.js dropdown (<x-ui.select-no-search name="jenis_kelamin" />)
        this.jenisKelaminContainer = page
            .locator('input[name="jenis_kelamin"]')
            .locator("..");
        this.jenisKelaminButton = this.jenisKelaminContainer.locator("button");

        this.passwordTextBox = page.locator('input[name="password"]');
        this.daftarButton = page.getByRole("button", { name: "Buat Akun" });
    }

    async goto() {
        await this.page.goto("/register");
    }

    /**
     * @param {"Laki-laki" | "Perempuan"} optionText
     */
    async selectJenisKelamin(optionText) {
        await this.jenisKelaminButton.click();
        await this.jenisKelaminContainer
            .getByText(optionText, { exact: true })
            .click();
    }

    async register(nama, telepon, tanggalLahir, jenisKelamin, password) {
        await this.namaTextBox.fill(nama);
        await this.teleponTextBox.fill(telepon);
        await this.tanggalLahirTextBox.fill(tanggalLahir);
        await this.selectJenisKelamin(jenisKelamin);
        await this.passwordTextBox.fill(password);
        await this.daftarButton.click();
    }
}
