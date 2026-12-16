export class LoginPage {
    constructor(page) {
        this.page = page;
        this.heading = page.getByRole("heading", { name: "Masuk" });
        this.teleponTextBox = page.locator('input[name="phone"]');
        this.passwordTextBox = page.locator('input[name="password"]');
        this.masukButton = page.getByRole("button", { name: "Login" });
    }

    async goto() {
        await this.page.goto("/login");
    }

    async login(telepon, password) {
        await this.teleponTextBox.fill(telepon);
        await this.passwordTextBox.fill(password);
        await this.masukButton.click();
    }
}
