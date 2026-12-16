export class AuthPage {
    constructor(page) {
        this.page = page;

        this.teleponTextBox = page.locator('input[name="phone"]');
        this.passwordTextBox = page.locator('input[name="password"]');
        this.masukButton = page.getByRole("button", { name: "Login" });

        this.namaTextBox = page.locator('input[name="name"]');
        this.teleponRegisterTextBox = page.locator('input[name="phone"]');
        this.tanggalLahirTextBox = page.locator('input[name="tanggal_lahir"]');
        this.jenisKelaminDropdown = this.passwordRegisterTextBox = page.locator(
            'input[name="password"]',
        );
    }

    async gotoLogin() {
        await this.page.goto("/login");
    }

    async login(telepon, password) {
        await this.teleponTextBox.fill(telepon);
        await this.passwordTextBox.fill(password);
        await this.masukButton.click();
    }

    async gotoRegister() {
        await this.page.goto("/register");
    }

    async register(nama, telepon, tanggal_lahir, jenis_kelamin, password) {
        await this.namaTextBox.fill(nama);
        await this.teleponRegisterTextBox.fill(telepon);
        await this.tanggalLahirTextBox.fill(tanggal_lahir);
        await this.jenisKelaminDropdown.selectOption(jenis_kelamin);
        await this.passwordRegisterTextBox.fill(password);
        await this.daftarButton.click();
    }
}
