import { v7 as uuidv7 } from "uuid";

export default class PaypalCheckout {
  constructor(page) {
    this.page = page;
  }

  async pressPaypalButton() {
    const popupPromise = this.page.waitForEvent("popup");
    const paypalFrame = this.page.frameLocator("[title='PayPal']").first();
    await paypalFrame.getByRole("link", { name: "PayPal" }).click();

    const popup = await popupPromise;
    // Listen before approving, as the popup can close while the approval is still being finished.
    const popupClosed = popup.waitForEvent("close");
    popupClosed.catch(() => {});
    await this.acceptPayment(popup);

    await popupClosed;
  }

  async acceptPayment(popup) {
    await popup
      .getByPlaceholder("Email")
      .fill("sb-uqeqf29136249@personal.example.com");
    if (await popup.getByRole("button", { name: "Next" }).isVisible()) {
      await popup.getByRole("button", { name: "Next" }).click();
    }
    await popup.getByPlaceholder("Password").fill("h5Hc/b8M");
    await popup.getByRole("button", { name: "Log In" }).click();

    // PayPal serves two versions of its approval page: the old one has a single button, the new one asks to
    // review the order first and may need one more confirmation before it closes.
    await popup
      .getByTestId("submit-button-initial")
      .or(popup.getByRole("button", { name: "Review Order" }))
      .click();
    await popup
      .getByRole("button", {
        name: /Complete Purchase|Pay Now|Agree and Continue/i,
      })
      .click({ timeout: 15000 })
      .catch(() => {});
  }

  async checkoutUsingCard() {
    const paypalFrame = this.page.frameLocator("[title='PayPal']").first();
    await paypalFrame
      .getByRole("link", { name: "Debit or Credit Card" })
      .click();

    const paypalCardForm = this.page.frameLocator("[title='paypal_card_form']");
    await paypalCardForm.getByLabel("Card number").fill("4698 4665 2050 8153");
    await paypalCardForm.getByLabel("Expires").fill("1125");
    await paypalCardForm.getByLabel("Security code").fill("141");
    await paypalCardForm.getByLabel("Mobile").fill("1234567890");

    if (await paypalCardForm.getByPlaceholder("First name").isVisible()) {
      await paypalCardForm.getByPlaceholder("First name").fill("John");
      await paypalCardForm.getByPlaceholder("Last name").fill("Doe");
      await paypalCardForm
        .getByPlaceholder("Address line 1")
        .fill("123 Main St");
      await paypalCardForm.getByPlaceholder("Town/City").fill("London");
      await paypalCardForm.getByPlaceholder("Postcode").fill("SW1A 1AA");
      await paypalCardForm
        .getByPlaceholder("Email")
        .fill(uuidv7() + "@example.com");
    }
    await paypalCardForm
      .getByRole("button", { name: /Buy Now|Continue/i })
      .click();
  }
}
