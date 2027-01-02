import { test, expect } from '../../fixtures';
import type { Page } from '@playwright/test';
import { CheckoutPage } from '../../pages/checkout.page';
import { OrderPage } from '../../pages/order.page';
import {
  createAwaitingOfflineOrder,
  createLiveEventWithPaidTicket,
  enableOfflinePayments,
  OFFLINE_PAYMENT_INSTRUCTIONS,
} from '../../api/factory';
import { uniqueEmail } from '../../utils/unique';

async function submitPaymentProof(page: Page, note?: string): Promise<void> {
  await page.locator('input[type="file"]').setInputFiles({
    name: 'receipt.pdf',
    mimeType: 'application/pdf',
    buffer: Buffer.from('%PDF-1.4\n%%EOF\n'),
  });
  if (note) await page.getByLabel('Note (optional)').fill(note);
  const response = page.waitForResponse(response =>
    response.url().includes('/payment-proof') && response.request().method() === 'POST'
  );
  await page.getByRole('button', { name: 'Submit payment proof' }).click();
  expect((await response).ok()).toBe(true);
  await expect(page.getByText('Payment proof submitted — pending organizer review.')).toBeVisible();
}

test.describe('payment links and payment proof', () => {
  test('a buyer sends a payment link, someone else submits proof, and the organizer confirms', { tag: '@smoke' }, async ({ page, browser, authedPage, api, account, mailpit }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId);
    await api.updateEventSettings(event.eventId, {
      payment_providers: ['STRIPE', 'OFFLINE'],
      offline_payment_instructions: OFFLINE_PAYMENT_INSTRUCTIONS,
      payment_links_enabled: true,
      payment_link_expiry_hours: 48,
    });
    const [occurrence] = await api.listOccurrences(event.eventId);
    await api.updateRefundPolicy(event.eventId, event.title, 'Refunds available before the event.', true);
    const [updatedOccurrence] = await api.listOccurrences(event.eventId);
    expect(updatedOccurrence.start_date).toBe(occurrence.start_date);
    expect(updatedOccurrence.end_date).toBe(occurrence.end_date);
    const buyerEmail = uniqueEmail('linkbuyer');
    const buyer = { firstName: 'Ray', lastName: 'Registrant', email: buyerEmail };

    const checkout = new CheckoutPage(page);
    await checkout.gotoPublicEvent(event.eventId, event.slug);
    await checkout.setFirstProductQuantity(1);
    await checkout.continueToCheckout();
    await checkout.fillOrderDetails(buyer);
    await checkout.fillFirstAttendee(buyer);
    await checkout.continueToPayment();

    await page.getByTestId('open-payment-link-modal').click();
    const modal = page.getByRole('dialog');
    await expect(modal.getByText('Send a payment link')).toBeVisible();
    await expect(modal.getByText('Your places are held for up to 2 days')).toBeVisible();
    await modal.getByTestId('create-payment-link-button').click();

    await expect(modal.getByText('Your payment link is ready')).toBeVisible();
    const paymentLink = await modal.getByLabel('Payment link').inputValue();
    expect(paymentLink).toMatch(/\/checkout\/\d+\/[^/]+\/payment\?session_identifier=[a-f0-9]{64}$/);
    await modal.getByTestId('payment-link-done-button').click();

    await expect(page.getByText('Payment link created')).toBeVisible();
    await expect(page.getByTestId('checkout-pay-by')).toBeVisible();
    await expect(page.getByTestId('checkout-timer')).toBeHidden();
    await expect(page.getByTestId('open-payment-link-modal')).toBeHidden();

    const linkEmail = await mailpit.waitForMessage(buyerEmail, { subjectContains: 'Payment link for your' });
    expect(await mailpit.getLinks(linkEmail.ID)).toContain(paymentLink);

    const payerContext = await browser.newContext({ ignoreHTTPSErrors: true });
    try {
      const payerPage = await payerContext.newPage();
      const orderResponse = payerPage.waitForResponse(response =>
        /\/order\/[^/?]+(?:\?|$)/.test(response.url()) && response.request().method() === 'GET'
      );
      await payerPage.goto(paymentLink);

      await expect(payerPage.getByText("You've been asked to pay for this order")).toBeVisible();
      const payerOrder = await (await orderResponse).json();
      expect(payerOrder.data).not.toHaveProperty('first_name');
      expect(payerOrder.data).not.toHaveProperty('last_name');
      expect(payerOrder.data).not.toHaveProperty('email');
      await expect(payerPage.getByText('Ray Registrant')).toBeHidden();
      await expect(payerPage.getByText(buyerEmail)).toBeHidden();
      await expect(payerPage.getByText('undefined')).toBeHidden();
      await expect(payerPage.getByText('Payment request')).toBeVisible();
      await expect(payerPage.getByRole('heading', { name: 'Pay for this order' })).toBeVisible();
      await expect(payerPage.getByTestId('open-payment-link-modal')).toBeHidden();

      await expect(payerPage.getByText('Refunds available before the event.')).toBeVisible();
      await payerPage.getByLabel('I acknowledge the refund policy').check();
      await new CheckoutPage(payerPage).chooseOfflinePayment();

      await expect(payerPage.getByText('Order placed, payment pending')).toBeVisible();
      await expect(payerPage.getByText(OFFLINE_PAYMENT_INSTRUCTIONS)).toBeVisible();
      await expect(payerPage.getByTestId('payment-reference')).toContainText(/O-[A-Z0-9]+/);

      await api.updateEventSettings(event.eventId, { offline_payment_reporting_enabled: false });
      await payerPage.reload();
      await expect(payerPage.getByRole('button', { name: 'Submit payment proof' })).toBeVisible();
      await api.updateEventSettings(event.eventId, { offline_payment_reporting_enabled: true });
      await payerPage.reload();
      await submitPaymentProof(payerPage, 'Paid by Acme Ltd, PO 4471');
      await expect(payerPage.getByText('undefined')).toBeHidden();
      await payerPage.reload();
      await expect(payerPage.getByText('Payment proof submitted — pending organizer review.')).toBeVisible();
    } finally {
      await payerContext.close();
    }

    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);
    const row = orders.rowByEmail(buyerEmail);
    await expect(row.getByText('Proof submitted')).toBeVisible();

    await orders.chooseRowAction(buyerEmail, 'Mark as paid');
    await expect(row.getByText('Paid', { exact: true })).toBeVisible();
  });

  test('on an offline-only event, a buyer places the order and shares the payment details with whoever is paying', async ({ page, browser, authedPage, api, account }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId);
    await enableOfflinePayments(api, event.eventId);
    await api.updateEventSettings(event.eventId, { payment_links_enabled: true });
    const buyerEmail = uniqueEmail('sharebuyer');
    const buyer = { firstName: 'Ray', lastName: 'Registrant', email: buyerEmail };

    const checkout = new CheckoutPage(page);
    await checkout.gotoPublicEvent(event.eventId, event.slug);
    await checkout.setFirstProductQuantity(1);
    await checkout.continueToCheckout();
    await checkout.fillOrderDetails(buyer);
    await checkout.fillFirstAttendee(buyer);
    await checkout.continueToPayment();

    await expect(page.getByTestId('offline-payment-button')).toHaveText('Place order');
    await expect(page.getByTestId('open-payment-link-modal')).toBeHidden();
    await checkout.chooseOfflinePayment();

    await expect(page.getByText('Your order is awaiting payment')).toBeVisible();
    await page.getByTestId('share-payment-details-button').click();
    const modal = page.getByRole('dialog');
    await expect(modal.getByText('Share the payment details')).toBeVisible();
    const shareLink = modal.getByLabel('Payment link');
    await expect(shareLink).toHaveValue(/\/checkout\/\d+\/[^/]+\/summary\?session_identifier=[a-f0-9]{64}$/);
    const paymentDetailsUrl = await shareLink.inputValue();
    await modal.getByTestId('share-payment-details-done-button').click();

    const payerContext = await browser.newContext({ ignoreHTTPSErrors: true });
    try {
      const payerPage = await payerContext.newPage();
      await payerPage.goto(paymentDetailsUrl);

      await expect(payerPage.getByText('Order placed, payment pending')).toBeVisible();
      await expect(payerPage.getByTestId('payment-amount-due')).toBeVisible();
      await expect(payerPage.getByTestId('payment-reference')).toBeVisible();
      await expect(payerPage.getByText(OFFLINE_PAYMENT_INSTRUCTIONS)).toBeVisible();
      await expect(payerPage.getByRole('heading', { name: 'Guests' })).toBeHidden();
      await expect(payerPage.getByTestId('share-payment-details-button')).toBeHidden();

      await submitPaymentProof(payerPage, 'Paid by Acme Ltd, PO 4471');
    } finally {
      await payerContext.close();
    }

    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);
    await expect(orders.rowByEmail(buyerEmail).getByText('Proof submitted')).toBeVisible();
  });

  test('a buyer paying offline submits proof for the organizer', async ({ page, authedPage, api, account, publicApi }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId);
    const order = await createAwaitingOfflineOrder(api, publicApi, event, { buyerEmail: uniqueEmail('reporter') });

    await page.goto(`/checkout/${event.eventId}/${order.orderShortId}/summary?session_identifier=${order.sessionId}`);
    await expect(page.getByText('Your order is awaiting payment')).toBeVisible();
    const placedOrder = (await api.listOrders(event.eventId)).find((candidate) => candidate.short_id === order.orderShortId);
    const reference = page.getByTestId('payment-reference');
    await expect(reference).toContainText(placedOrder!.public_id);
    await expect(reference.getByRole('button', { name: 'Copy payment reference' })).toBeVisible();
    await submitPaymentProof(page);

    await page.reload();
    await expect(page.getByText('Payment proof submitted — pending organizer review.')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Submit payment proof' })).toBeVisible();

    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);
    await expect(orders.rowByEmail(order.buyerEmail).getByText('Proof submitted')).toBeVisible();

    await orders.chooseRowAction(order.buyerEmail, 'Manage order');
    const drawer = orders.detailsDrawer();
    await expect(drawer.getByRole('heading', { name: 'Payment proof' })).toBeVisible();
    await expect(drawer.getByRole('button', { name: 'Preview uploaded proof' })).toBeVisible();

    await orders.chooseDrawerAction('Mark as paid');
    await expect(drawer.getByText('Paid', { exact: true })).toBeVisible();
  });

  test('buyers can submit proof but cannot create links when the organizer has disabled them', async ({ page, api, account, publicApi }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId);
    const order = await createAwaitingOfflineOrder(api, publicApi, event, { buyerEmail: uniqueEmail('noreport') });
    await api.updateEventSettings(event.eventId, {
      offline_payment_reporting_enabled: false,
      offline_payment_order_reference_enabled: false,
      payment_links_enabled: false,
    });

    await page.goto(`/checkout/${event.eventId}/${order.orderShortId}/summary?session_identifier=${order.sessionId}`);
    await expect(page.getByText(OFFLINE_PAYMENT_INSTRUCTIONS)).toBeVisible();
    await expect(page.getByTestId('payment-reference')).toBeHidden();
    await expect(page.getByTestId('share-payment-details-button')).toBeHidden();
    await expect(page.getByRole('button', { name: 'Submit payment proof' })).toBeVisible();

    const checkout = new CheckoutPage(page);
    await checkout.gotoPublicEvent(event.eventId, event.slug);
    await checkout.setFirstProductQuantity(1);
    await checkout.continueToCheckout();
    const buyer = { firstName: 'No', lastName: 'Link', email: uniqueEmail('nolink') };
    await checkout.fillOrderDetails(buyer);
    await checkout.fillFirstAttendee(buyer);
    await checkout.continueToPayment();
    await expect(page.getByTestId('offline-payment-button')).toBeVisible();
    await expect(page.getByTestId('open-payment-link-modal')).toBeHidden();
  });
});
