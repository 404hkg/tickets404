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
    await expect(row.getByText('Awaiting proof')).toBeVisible();

    await orders.chooseRowAction(order.buyerEmail, 'Mark as paid');

    await expect(row.getByText('Paid', { exact: true })).toBeVisible();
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

  for (const scenario of [
    { name: 'processing fee', fee: 3.25, totalFee: 5, refunded: 7.5, expected: '14.25', full: '17.50', custom: '8.75', currency: 'USD' },
    { name: 'legacy fee fallback', fee: undefined, totalFee: 5, refunded: 7.5, expected: '12.50', full: '17.50', custom: '8.75', currency: 'USD' },
    { name: 'fee larger than remaining', fee: 30, totalFee: 5, refunded: 7.5, expected: '0.00', full: '17.50', custom: '8.75', currency: 'USD' },
    { name: 'three-decimal currency fee', fee: 3.125, totalFee: 5, refunded: 7.5, expected: '14.375', full: '17.500', custom: '8.750', currency: 'KWD' },
    { name: 'zero-decimal currency fee', fee: 3, totalFee: 5, refunded: 7, expected: '15', full: '18', custom: '8', currency: 'JPY' },
  ]) {
    test(`refund amount defaults excluding ${scenario.name}`, async ({ authedPage, api, account, publicApi }) => {
      const event = await createLiveEventWithPaidTicket(api, account.organizerId, 25);
      const order = await createCompletedPaidOrder(api, publicApi, event, { buyerEmail: uniqueEmail() });
      const orders = new OrderPage(authedPage);
      await orders.goto(event.eventId);

      await authedPage.route(new RegExp(`/events/${event.eventId}/orders/\\d+$`), async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        body.data.total_gross = 25;
        body.data.total_refunded = scenario.refunded;
        body.data.total_fee = scenario.totalFee;
        body.data.currency = scenario.currency;
        if (scenario.fee === undefined) {
          delete body.data.refund_processing_fee;
        } else {
          body.data.refund_processing_fee = scenario.fee;
        }
        await route.fulfill({ response, json: body });
      });

      await orders.chooseRowAction(order.buyerEmail, 'Refund order');
      const amount = authedPage.getByLabel(/^Refund amount/);
      const includeFee = authedPage.getByRole('checkbox', { name: 'Include processing fee in refund' });
      await expect(includeFee).not.toBeChecked();
      await expect(amount).toHaveValue(scenario.expected);
      await expect(authedPage.getByText('Subtotal', { exact: true })).toBeVisible();
      await expect(authedPage.getByText('Remaining amount excluding processing fee')).toBeVisible();
      await expect(authedPage.getByText('Processing fee (retained)')).toBeVisible();
      const feeRow = authedPage.getByText('Processing fee (retained)').locator('..');
      if (scenario.fee === 30) await expect(feeRow).toContainText('17.50');
      let refundPosts = 0;
      await authedPage.route(`**/events/${event.eventId}/orders/*/refund`, (route) => {
        refundPosts++;
        return route.fulfill({ status: 200, json: { data: {} } });
      });
      if (scenario.fee === 3.25) {
        await amount.fill('16');
        await amount.press('Enter');
        await expect(authedPage.getByText('Enter a valid refund amount')).toBeVisible();
        expect(refundPosts).toBe(0);
      }
      await includeFee.check();
      await expect(amount).toHaveValue(scenario.full);
      await expect(authedPage.getByText('Processing fee (included)')).toBeVisible();
      if (scenario.fee === 3.25) {
        await amount.fill('15.25');
        await expect(authedPage.getByText('Refund excluding processing fee', { exact: true }).locator('..')).toContainText('14.25');
        await expect(authedPage.getByText('Processing fee (included)').locator('..')).toContainText('1.00');
        await expect(authedPage.getByText('Total refund').locator('..')).toContainText('15.25');
      }
      await includeFee.uncheck();
      await expect(amount).toHaveValue(scenario.expected);
      if (scenario.fee === 30) await includeFee.check();
      await amount.fill(scenario.custom);
      await expect(authedPage.getByText('Total refund').locator('..')).toContainText(scenario.custom);
      await authedPage.getByRole('checkbox', { name: /Send refund notification email/ }).check();
      await expect(amount).toHaveValue(scenario.custom);

      const refundRequest = authedPage.waitForRequest((request) =>
        request.method() === 'POST' && request.url().endsWith('/refund'),
      );
      await authedPage.getByRole('button', { name: 'Record Refund' }).click();
      expect((await refundRequest).postDataJSON()).toMatchObject({
        amount: Number(scenario.custom),
        include_processing_fee: scenario.fee === 30,
      });
    });
  }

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
