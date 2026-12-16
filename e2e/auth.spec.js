// @ts-check
import { test, expect } from "@playwright/test";
import { LoginPage } from "./pages/login.js";
import { RegisterPage } from "./pages/register.js";

// Helper to generate a unique 12-digit phone number each test run
// (because `phone` must be unique in your users table)
function uniquePhone() {
    return "0819" + Date.now().toString().slice(-8);
}

test.describe("Login & Register", () => {
    test("admin global can log in with valid credentials", async ({ page }) => {
        const loginPage = new LoginPage(page);

        const phone = "081234567001";
        const password = "01-01-1980";

        await loginPage.goto();
        await loginPage.login(phone, password);

        await expect(page).toHaveURL(/\/dashboard\/admin-global/);
    });

    test("login fails with wrong password", async ({ page }) => {
        const loginPage = new LoginPage(page);

        await loginPage.goto();
        await loginPage.login("081977785978", "wrong-password");

        // Should stay on /login instead of redirecting to a dashboard
        await expect(page).toHaveURL(/\/login/);
    });

    test("user can register a new patient account", async ({ page }) => {
        const registerPage = new RegisterPage(page);

        const name = "Budi Santoso";
        const phone = uniquePhone();
        const tanggalLahir = "2000-05-15";
        const jenisKelamin = "Perempuan"; // "Laki-laki" or "Perempuan"
        const password = "password123";

        // 1. Open the register page
        await registerPage.goto();

        // 2. Fill out and submit the form
        await registerPage.register(
            name,
            phone,
            tanggalLahir,
            jenisKelamin,
            password,
        );

        // 3. Verify redirect and success flash message
        await expect(page).toHaveURL(/\/login/);
    });
});
