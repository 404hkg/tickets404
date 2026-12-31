import { test, expect } from '../../fixtures';
import { CheckoutPage } from '../../pages/checkout.page';
import { createLiveEventWithFreeTicket, createLiveEventWithPaidTicket, enableOfflinePayments } from '../../api/factory';
import { uniqueEmail } from '../../utils/unique';

const policy = 'Refunds are available until seven days before the event.';

test('a free order requires acknowledgement before completion', async ({ page, api, account }) => {
  const event = await createLiveEventWithFreeTicket(api, account.organizerId);
  await api.updateRefundPolicy(event.eventId, event.title, policy, true);
  const buyer = { firstName: 'Free', lastName: 'Buyer', email: uniqueEmail('free-policy') };
  const checkout = new CheckoutPage(page);
  await checkout.gotoPublicEvent(event.eventId, event.slug);
  await checkout.setFirstProductQuantity(1);
  await checkout.continueToCheckout();
  await checkout.fillOrderDetails(buyer);
  await checkout.fillFirstAttendee(buyer);
  await expect(page.getByText(policy)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Complete Order' })).toBeDisabled();
  await page.getByLabel('I acknowledge the refund policy').check();
  const request = page.waitForRequest(request => request.method() === 'PUT' && /\/public\/events\/\d+\/order\/[^/]+$/.test(new URL(request.url()).pathname));
  await checkout.completeFreeOrder();
  expect((await request).postDataJSON().refund_policy_acknowledged).toBe(true);
  await expect(page.getByText(`You're going to ${event.title}`)).toBeVisible();
});

for (const required of [true, false]) {
  test(`offline payment ${required ? 'requires' : 'optionally allows'} acknowledgement`, async ({ page, api, account }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId);
    await enableOfflinePayments(api, event.eventId);
    await api.updateRefundPolicy(event.eventId, event.title, policy, required);
    const buyer = { firstName: 'Offline', lastName: 'Buyer', email: uniqueEmail('offline-policy') };
    const checkout = new CheckoutPage(page);
    await checkout.gotoPublicEvent(event.eventId, event.slug);
    await checkout.setFirstProductQuantity(1);
    await checkout.continueToCheckout();
    await checkout.fillOrderDetails(buyer);
    await checkout.fillFirstAttendee(buyer);
    await checkout.continueToPayment();
    await expect(page.getByText(policy)).toBeVisible();
    const button = page.getByTestId('offline-payment-button');
    if (required) {
      await expect(button).toBeDisabled();
      await page.getByLabel('I acknowledge the refund policy').check();
    } else {
      await expect(button).toBeEnabled();
    }
    const request = page.waitForRequest(request => request.method() === 'POST' && request.url().includes('/await-offline-payment'));
    await checkout.chooseOfflinePayment();
    expect((await request).postDataJSON().refund_policy_acknowledged).toBe(required);
    await expect(page.getByText('Your order is awaiting payment')).toBeVisible();
  });
}
