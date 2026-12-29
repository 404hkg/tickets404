import { test, expect } from '../../fixtures';
import { OrderPage } from '../../pages/order.page';
import { createAwaitingOfflineOrder, createCompletedPaidOrder, createLiveEventWithPaidTicket } from '../../api/factory';
import { uniqueEmail } from '../../utils/unique';

test.describe('offline orders', () => {
  test('an organizer marks an awaiting-offline-payment order as paid', async ({ authedPage, api, account, publicApi }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId);
    const order = await createAwaitingOfflineOrder(api, publicApi, event, { buyerEmail: uniqueEmail() });

    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);

    const row = orders.rowByEmail(order.buyerEmail);
    await expect(row).toBeVisible();
    await expect(row.getByText('Awaiting Payment')).toBeVisible();

    await orders.chooseRowAction(order.buyerEmail, 'Mark as paid');

    await expect(row.getByText('Completed')).toBeVisible();
  });

  test('an organizer records a refund for a paid offline order', async ({ authedPage, api, account, publicApi }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId, 25);
    const order = await createCompletedPaidOrder(api, publicApi, event, { buyerEmail: uniqueEmail() });

    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);
    await orders.chooseRowAction(order.buyerEmail, 'Refund order');

    await expect(authedPage.getByRole('heading', { name: /^Refund Order/ }).first()).toBeVisible();
    await expect(authedPage.getByText('This order was paid offline', { exact: false })).toBeVisible();
    await expect(authedPage.getByRole('radio', { name: 'Cancel all tickets' })).toBeChecked();
    await expect(authedPage.getByRole('radio', { name: 'Cancel selected tickets' })).toHaveCount(0);
    await authedPage.getByRole('button', { name: 'Record Refund' }).click();

    await expect(orders.rowByEmail(order.buyerEmail).getByText(/Refunded/)).toBeVisible();
  });

  test('a partial refund retries safely and cancels selected tickets', async ({ authedPage, api, account, publicApi }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId, 25);
    const order = await createCompletedPaidOrder(api, publicApi, event, { buyerEmail: uniqueEmail(), quantity: 2 });
    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);
    await orders.chooseRowAction(order.buyerEmail, 'Refund order');

    await authedPage.getByRole('radio', { name: 'Partial refund' }).check();
    await expect(authedPage.getByRole('radio', { name: 'Keep all tickets valid' })).toBeChecked();
    await authedPage.getByLabel('Refund amount').fill('12.50');
    await authedPage.getByRole('radio', { name: 'Cancel selected tickets' }).check();
    const dialog = authedPage.getByRole('dialog');
    const attendee = dialog.getByRole('group', { name: 'Select tickets' }).getByRole('checkbox').first();
    await attendee.check();
    await expect(dialog.getByRole('checkbox', { name: 'Send refund notification email' })).toBeChecked();

    const requests: Record<string, unknown>[] = [];
    await authedPage.route('**/orders/*/refund', async route => {
      requests.push(route.request().postDataJSON());
      if (requests.length === 1) {
        await route.fulfill({ status: 503, json: { message: 'Temporary failure' } });
      } else if (requests.length === 2) {
        await route.fulfill({ status: 422, json: { message: 'Refund failed', error_code: 'REFUND_REQUEST_FAILED' } });
      } else {
        await route.continue();
      }
    });
    await dialog.getByRole('button', { name: 'Record Refund' }).click();
    await expect.poll(() => requests.length).toBe(1);
    await dialog.getByRole('button', { name: 'Record Refund' }).click();
    await expect.poll(() => requests.length).toBe(2);
    await dialog.getByRole('button', { name: 'Record Refund' }).click();
    await expect.poll(() => requests.length).toBe(3);
    expect(requests[0]).toMatchObject({
      amount: 12.5, refund_type: 'PARTIAL', ticket_action: 'VOID_SELECTED',
      notify_buyer: true, cancel_order: false,
    });
    expect(requests[0].attendee_ids).toHaveLength(1);
    expect(requests[0].request_id).toBe(requests[1].request_id);
    expect(requests[2].request_id).not.toBe(requests[1].request_id);
    await expect(orders.rowByEmail(order.buyerEmail).getByText(/Partially refunded/)).toBeVisible();
    await expect(orders.rowByEmail(order.buyerEmail).getByText(/1 Cancelled/)).toBeVisible();
  });

  test('an organizer cancels a paid offline order and refunds it in one step', async ({ authedPage, api, account, publicApi }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId, 25);
    const order = await createCompletedPaidOrder(api, publicApi, event, { buyerEmail: uniqueEmail() });

    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);
    await orders.chooseRowAction(order.buyerEmail, 'Cancel order');

    await expect(authedPage.getByRole('checkbox', { name: 'Also refund this order' })).toBeChecked();
    await orders.confirmCancelOrder();

    const row = orders.rowByEmail(order.buyerEmail);
    await expect(row.getByText('Cancelled', { exact: true })).toBeVisible();
    await expect(row.getByText(/Refunded/)).toBeVisible();
  });

  test('a pending cancellation refund is shown as processing', async ({ authedPage, api, account, publicApi }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId, 25);
    const order = await createCompletedPaidOrder(api, publicApi, event, { buyerEmail: uniqueEmail() });
    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);
    await orders.chooseRowAction(order.buyerEmail, 'Cancel order');
    await authedPage.route('**/orders/*/cancel', async route => {
      await route.fulfill({ status: 200, json: { data: { refund_status: 'REFUND_PENDING' } } });
    });

    await orders.confirmCancelOrder();
    await expect(authedPage.getByText('Your refund is processing.')).toBeVisible();
    await expect(authedPage.getByText('Order has been canceled and refunded. The order owner has been notified.')).toHaveCount(0);
  });

  test('an organizer cancels a paid manually created order and refunds it in one step', async ({ authedPage, api, account }) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId, 25);
    const buyerEmail = uniqueEmail('manual');
    await api.createAttendee(event.eventId, {
      product_id: event.productId,
      product_price_id: event.priceId,
      email: buyerEmail,
      first_name: 'Manual',
      last_name: 'Attendee',
      amount_paid: 25,
      send_confirmation_email: false,
      locale: 'en',
    });

    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);
    await orders.chooseRowAction(buyerEmail, 'Cancel order');

    await expect(authedPage.getByRole('checkbox', { name: 'Also refund this order' })).toBeChecked();
    await orders.confirmCancelOrder();

    const row = orders.rowByEmail(buyerEmail);
    await expect(row.getByText('Cancelled', { exact: true })).toBeVisible();
    await expect(row.getByText(/Refunded/)).toBeVisible();
  });
});
