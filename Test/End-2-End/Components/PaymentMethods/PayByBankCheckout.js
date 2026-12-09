import { expect } from "@playwright/test";
import CheckoutPage from "../CheckoutPage";
import { clickDismissingCookies, rejectCookies } from "../CookieBanner";

export default class PayByBankCheckout {
  constructor(page) {
    this.page = page;
    this.checkoutPage = new CheckoutPage(page);
  }

  /*
   * The Rvvup JS SDK opens pay by bank in an overlay holding the Rvvup checkout iframe.
   */
  overlayFrame() {
    return this.page.frameLocator("#rvvup-overlay iframe");
  }

  /*
   * On the checkout page, place a pay by bank order and complete it
   */
  async checkout() {
    await this.checkoutPage.selectPayByBank();
    await this.checkoutPage.pressPlaceOrder();

    const frame = this.overlayFrame();
    await rejectCookies(frame);
    await clickDismissingCookies(
      frame,
      frame.getByRole("button", { name: "Mock Bank" }),
      frame.getByRole("button", { name: "Continue on desktop" }),
    );
    await clickDismissingCookies(
      frame,
      frame.getByRole("button", { name: "Continue on desktop" }),
    );
  }

  async cancel() {
    await this.checkoutPage.selectPayByBank();
    await this.checkoutPage.pressPlaceOrder();

    const frame = this.overlayFrame();
    await rejectCookies(frame);
    await clickDismissingCookies(
      frame,
      frame.getByRole("button", { name: "Natwest" }),
      frame.getByRole("button", { name: "Continue on desktop" }),
    );
    await clickDismissingCookies(
      frame,
      frame.getByRole("button", { name: "Continue on desktop" }),
    );

    await frame.getByRole("button", { name: "Cancel" }).click();
    await expect(this.page.getByText("Payment canceled")).toBeVisible();
  }

  async declineInsufficientFunds() {
    await this.checkoutPage.selectPayByBank();
    await this.checkoutPage.pressPlaceOrder();

    const frame = this.overlayFrame();
    await rejectCookies(frame);
    await clickDismissingCookies(
      frame,
      frame.getByRole("button", { name: "Natwest" }),
      frame.getByRole("button", { name: "Continue on desktop" }),
    );
    await clickDismissingCookies(
      frame,
      frame.getByRole("button", { name: "Continue on desktop" }),
    );

    await this.page
      .locator("input#customer-number")
      .pressSequentially("123456789012");
    await this.page.locator("button#customer-number-login").click();

    await this.page.locator("input#pin-1").pressSequentially("5");
    await this.page.locator("input#pin-2").pressSequentially("7");
    await this.page.locator("input#pin-3").pressSequentially("2");
    await this.page.locator("input#password-1").pressSequentially("4");
    await this.page.locator("input#password-2").pressSequentially("3");
    await this.page.locator("input#password-3").pressSequentially("6");
    await this.page.getByRole("button", { name: "Continue" }).click();

    await this.page
      .locator("dl")
      .filter({ hasText: "Account NameSydney Beard (Personal Savings)" })
      .getByRole("button", { name: "Select account" })
      .click();
    await this.page.getByRole("button", { name: "Confirm payment" }).click();

    await expect(this.page.getByText(/Insufficient funds/)).toBeVisible();
  }

  async exitModalBeforeCompletingTransaction() {
    await this.checkoutPage.selectPayByBank();
    await this.checkoutPage.pressPlaceOrder();

    const frame = this.overlayFrame();
    await rejectCookies(frame);
    await clickDismissingCookies(
      frame,
      frame.getByRole("button", { name: "Natwest" }),
      frame.getByRole("button", { name: "Continue on desktop" }),
    );

    // we want to open modal, open natwest in a new tab, close modal,
    // complete natwest transaction, see where the redirect sends us to
    await clickDismissingCookies(
      frame,
      frame.getByRole("button", { name: "Continue on desktop" }),
    );

    await this.page
      .locator("input#customer-number")
      .pressSequentially("123456789012");
    await this.page.locator("button#customer-number-login").click();

    await this.page.locator("input#pin-1").pressSequentially("5");
    await this.page.locator("input#pin-2").pressSequentially("7");
    await this.page.locator("input#pin-3").pressSequentially("2");
    await this.page.locator("input#password-1").pressSequentially("4");
    await this.page.locator("input#password-2").pressSequentially("3");
    await this.page.locator("input#password-3").pressSequentially("6");
    await this.page.getByRole("button", { name: "Continue" }).click();
  }
}
