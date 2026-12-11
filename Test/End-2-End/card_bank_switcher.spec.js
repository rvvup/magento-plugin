import { expect, test } from "@playwright/test";
import VisitCheckoutPayment from "./Pages/VisitCheckoutPayment";
import CheckoutPage from "./Components/CheckoutPage";
import CardCheckout, {
  BANK_SWITCHER_TEST_CARD_NUMBER,
} from "./Components/PaymentMethods/CardCheckout";
import PayByBankCheckout from "./Components/PaymentMethods/PayByBankCheckout";
import OrderConfirmation from "./Components/OrderConfirmation";

test.describe("card bank switcher", () => {
  let card;

  test.beforeEach(async ({ page }) => {
    await new VisitCheckoutPayment(page).visit();
    card = new CardCheckout(page);
    await card.selectCard();
    await card.typeCardDetails(BANK_SWITCHER_TEST_CARD_NUMBER);
    await expect(card.bankSwitcherLocator()).toBeVisible();
  });

  test("the card button stays until a bank is chosen", async ({ page }) => {
    await expect(page.getByRole("button", { name: "Pay with Card" })).toBeVisible();
    await expect(page.getByRole("button", { name: "Place Order" })).toHaveCount(0);
  });

  test("choosing a bank swaps the card button for Place Order and cancelling swaps it back", async ({
    page,
  }) => {
    await card.chooseBankInSwitcher();
    await expect(page.getByRole("button", { name: "Place Order" })).toBeVisible();
    await expect(page.getByRole("button", { name: "Pay with Card" })).toHaveCount(0);

    await card.cancelBankInSwitcher();
    await expect(page.getByRole("button", { name: "Pay with Card" })).toBeVisible();
    await expect(page.getByRole("button", { name: "Place Order" })).toHaveCount(0);
  });

  test("the chosen bank survives switching payment methods", async ({ page }) => {
    await card.chooseBankInSwitcher();

    await page.getByLabel("Check / Money order").click();
    await card.selectCard();

    await expect(page.getByRole("button", { name: "Place Order" })).toBeVisible();
    await expect(page.getByRole("button", { name: "Pay with Card" })).toHaveCount(0);
  });

  test("Place Order pays with the chosen bank through the pay by bank journey", async ({
    page,
  }) => {
    await card.chooseBankInSwitcher();
    await new CheckoutPage(page).pressPlaceOrder();

    const payByBank = new PayByBankCheckout(page);
    await expect(payByBank.overlayFrame().locator("body")).toContainText(
      /You are paying with\s*Barclays/i,
    );
    await payByBank.payWithMockBankInsteadOfTheChosenBank();

    await new OrderConfirmation(page).expectOnOrderConfirmation();
  });
});
