import { expect, test } from "@playwright/test";
import VisitCheckoutPayment from "./Pages/VisitCheckoutPayment";
import CheckoutPage from "./Components/CheckoutPage";

test("Clearpay infographic updates when total changes on checkout page", async ({
  page,
}) => {
  const checkoutPage = new CheckoutPage(page);

  await new VisitCheckoutPayment(page).visit();
  await page.getByLabel("Clearpay").click();

  const initialGrandTotal = await checkoutPage.getGrandTotalValue();

  await checkoutPage.applyDiscountCode("H20");

  await expect(await checkoutPage.getGrandTotalElement()).not.toHaveText(
    initialGrandTotal,
  );

  const currentGrandTotal = await checkoutPage.getGrandTotalValue(true);
  let clearpayPayBy4Amount = (
    Math.round((parseFloat(currentGrandTotal) / 4) * 100) / 100
  ).toString();

  await expect(
    await page
      .frameLocator("#placeholder-payment-iframe-rvvup_CLEARPAY")
      .frameLocator("iframe")
      .first()
      .getByText("£")
      .first(),
  ).toContainText(clearpayPayBy4Amount);
});

test("Pay by bank infographic is loaded", async ({ page }) => {
  await new VisitCheckoutPayment(page).visit();

  await page.getByLabel("Pay by Bank").click();

  // The SDK renders the infographic itself, into the widget element that replaced the summary iframe.
  await expect(
    page.locator('rvvup-widget[data-method="PAY_BY_BANK"]'),
  ).toHaveAttribute("data-type", "infographic");
});
