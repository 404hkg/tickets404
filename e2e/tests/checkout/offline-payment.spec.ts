import { test, expect } from '../../fixtures';
import { CheckoutPage } from '../../pages/checkout.page';
import {
  createLiveEventWithProduct,
  enableOfflinePayments,
  OFFLINE_PAYMENT_INSTRUCTIONS,
} from '../../api/factory';
import { uniqueEmail, uniqueName } from '../../utils/unique';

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
      support_email: 'support@example.com',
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
    const paymentSteps = page.getByTestId('pay-later-steps');
    await expect(paymentSteps).toBeVisible();
    await expect(page.getByText('How offline payment works')).toBeVisible();
    await expect(paymentSteps.locator('li')).toHaveCount(4);
    await expect(paymentSteps.locator('li').nth(0)).toHaveText('Click Place order.');
    await expect(paymentSteps.locator('li').nth(1)).toHaveText('Payment instructions appear on the next screen.');
    await expect(paymentSteps.locator('li').nth(2)).toHaveText('Upload proof of payment.');
    await expect(paymentSteps.locator('li').nth(3)).toHaveText('Wait for confirmation from the organizer. You will be notified by email.');
    await expect(page.getByText(/Note: Your ticket is not valid until the organizer confirms your payment/)).toBeVisible();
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
    await expect(page.getByRole('heading', {name: 'Already paid?'})).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'How to pay' })).toBeVisible();
    await expect(page.getByRole('link', {name: 'support@example.com'})).toHaveAttribute('href', 'mailto:support@example.com');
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

    await page.locator('input[type="file"]').setInputFiles({
      name: 'receipt.pdf',
      mimeType: 'application/pdf',
      buffer: Buffer.from('%PDF-1.4\n%%EOF\n'),
    });
    await page.getByRole('button', { name: 'Submit payment proof' }).click();
    await expect(page.getByText('Payment proof submitted — pending organizer review.')).toBeVisible();
    await expect(page.getByText("The organizer knows you've paid")).toHaveCount(0);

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

  test('shows the credit-card processing fee note when a fee varies by payment method', async ({ page, api, account }) => {
    const { id: accountId } = await api.getAccount();
    const fee = await api.createTaxOrFee(accountId, {
      name: uniqueName('Card Processing Fee'),
      calculation_type: 'FIXED',
      type: 'FEE',
      rate: 2,
      is_active: true,
      is_default: false,
      payment_method_scope: 'STRIPE_ONLY',
    });
    const event = await createLiveEventWithProduct(api, {
      organizerId: account.organizerId,
      price: 25,
      taxIds: [fee.id],
    });
    await enableOfflinePayments(api, event.eventId);
    await api.updateEventSettings(event.eventId, { payment_providers: ['STRIPE', 'OFFLINE'] });

    const checkout = new CheckoutPage(page);
    await checkout.gotoPublicEvent(event.eventId, event.slug);
    await checkout.setFirstProductQuantity(1);

    await expect(page.getByText('Processing fee may apply to credit card payment.', { exact: true })).toBeVisible();
    await expect(
      page.getByText(
        'This price uses the lower available total. It may change if you switch between card and offline payment.',
        { exact: true },
      ),
    ).toHaveCount(0);
  });
});
