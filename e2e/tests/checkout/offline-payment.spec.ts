import { test, expect } from '../../fixtures';
import { CheckoutPage } from '../../pages/checkout.page';
import {
  createLiveEventWithProduct,
  enableOfflinePayments,
  OFFLINE_PAYMENT_INSTRUCTIONS,
} from '../../api/factory';
import { uniqueEmail } from '../../utils/unique';

test.describe('offline payment checkout', () => {
  test('a buyer completes an offline-payment order and it is marked as paid', { tag: '@smoke' }, async ({ page, api, account, mailpit }) => {
    const event = await createLiveEventWithProduct(api, { organizerId: account.organizerId, price: 25, currency: 'HKD' });
    await enableOfflinePayments(api, event.eventId);
    await api.updateEventSettings(event.eventId, {
      fps_proxy_type: 'FPS_ID',
      fps_proxy_value: '1234567',
      fps_payee_name: 'Example Payee',
      fps_qr_enabled: true,
      payme_display_name: 'Example PayMe',
      payme_qr_image_url: 'https://example.com/payme-qr.png',
      payme_instructions: 'Include your order reference.',
      payme_paylink_url: 'https://payme.hsbc/example',
      offline_payment_help_note: 'Contact the organizer for payment help.',
    });
    const buyerEmail = uniqueEmail('offlinebuyer');
    const buyer = { firstName: 'Offline', lastName: 'Buyer', email: buyerEmail };

    const checkout = new CheckoutPage(page);
    await checkout.gotoPublicEvent(event.eventId, event.slug);
    await checkout.setFirstProductQuantity(1);
    await checkout.continueToCheckout();
    await checkout.fillOrderDetails(buyer);
    await checkout.fillFirstAttendee(buyer);
    await checkout.continueToPayment();

    await expect(page.getByRole('link', { name: 'Change: Ferry selections' })).toBeHidden();
    await expect(page.getByTestId('pay-later-steps')).toBeVisible();
    await expect(page.getByText('How PayMe / FPS / Bank transfer works')).toBeVisible();
    await expect(page.getByText('Click Place order first to reserve your tickets and ferry seats. Do not transfer money yet', { exact: false })).toBeVisible();
    await expect(page.getByText(OFFLINE_PAYMENT_INSTRUCTIONS)).toBeHidden();
    await expect(page.getByText('FPS proxy: 1234567')).toBeHidden();
    await expect(page.getByText('Example Payee')).toBeHidden();
    await expect(page.getByText('Example PayMe')).toBeHidden();
    await expect(page.getByAltText('PayMe QR code')).toBeHidden();
    await expect(page.getByText('Include your order reference.')).toBeHidden();
    await expect(page.getByRole('link', { name: 'Open PayMe' })).toBeHidden();
    await expect(page.getByText('Contact the organizer for payment help.')).toBeHidden();
    await expect(page.getByTestId('payment-reference')).toBeHidden();
    await expect(page.locator('#fps-order-qr')).toBeHidden();
    await expect(page.getByTestId('offline-payment-button')).toHaveText('Place order');
    await expect(page.getByTestId('pay-later-amount')).toContainText('due after you place your order');
    await checkout.chooseOfflinePayment();

    await expect(page.getByText('Your order is awaiting payment')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'How to pay' })).toBeVisible();
    await expect(page.getByTestId('payment-amount-due')).toBeVisible();
    await expect(page.getByTestId('payment-reference')).toBeVisible();
    await expect(page.getByText(OFFLINE_PAYMENT_INSTRUCTIONS)).toBeVisible();
    await expect(page.locator('#fps-order-qr')).toBeVisible();
    await expect(page.getByText('FPS proxy: 1234567')).toBeVisible();
    await expect(page.getByText('Example Payee')).toBeVisible();
    await expect(page.getByText('Example PayMe')).toBeVisible();
    await expect(page.getByAltText('PayMe QR code')).toHaveAttribute('src', 'https://example.com/payme-qr.png');
    await expect(page.getByAltText('PayMe QR code')).toBeVisible();
    await expect(page.getByText('Include your order reference.')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Open PayMe' })).toHaveAttribute('href', 'https://payme.hsbc/example');
    await expect(page.getByText('Contact the organizer for payment help.').first()).toBeVisible();
    await mailpit.waitForMessage(buyerEmail, { subjectContains: 'Order placed: payment needed' });

    const emailsBeforePayment = (await mailpit.search(buyerEmail)).length;
    const orderShortId = page.url().match(/\/checkout\/\d+\/([^/?]+)\/summary/)![1];
    const orderId = await api.findOrderIdByShortId(event.eventId, orderShortId);
    await api.markOrderAsPaid(event.eventId, orderId);

    await page.reload();
    await page.waitForLoadState('networkidle');

    await expect(page.getByText(`You're going to ${event.title}`)).toBeVisible();
    await expect(page.getByText('Confirmation sent to')).toBeVisible();
    await expect(page.getByText('Your order is awaiting payment')).toBeHidden();

    await expect
      .poll(async () => (await mailpit.search(buyerEmail)).length, { timeout: 15_000 })
      .toBeGreaterThan(emailsBeforePayment);
    await mailpit.waitForMessage(buyerEmail, { subjectContains: 'Your Order is Confirmed' });
  });
});
