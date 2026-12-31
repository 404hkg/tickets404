import { test, expect } from '../../fixtures';
import { createDraftEvent, createLiveEventWithFreeTicket } from '../../api/factory';
import { CheckoutPage } from '../../pages/checkout.page';
import { FerryPage } from '../../pages/ferry.page';
import { API_BASE_URL } from '../../utils/env';
import { uniqueEmail, uniqueName } from '../../utils/unique';

test('duplicating a sailing prefills a new sailing without changing the original', async ({ authedPage, api, account }) => {
  const event = await createDraftEvent(api, account.organizerId);
  const base = `${API_BASE_URL}events/${event.eventId}/ferry`;
  const headers = { Accept: 'application/json', Authorization: 'Bearer ' + account.token };
  const create = async (path: string, data: object) => {
    const response = await authedPage.context().request.post(`${base}/${path}`, { headers, data });
    expect(response.ok(), await response.text()).toBeTruthy();
    return (await response.json()).data;
  };
  const pier = await create('piers', { name: 'North Pier', colour: '#123456', symbol: 'star' });
  const source = await create('sailings', {
    direction: 'RETURN', departure_pier_id: pier.id, departs_at: '2035-07-01T10:00:00Z',
    arrives_at: '2035-07-01T11:00:00Z', arrival_label: 'Island', boat_name: 'Original boat',
    capacity: 50, staff_hold: 5, min_passengers: 10, confirmation_deadline_at: '2035-06-30T10:00:00Z',
    include_processing_fee_on_refund: false, refund_window_hours: 24, description: 'Sailing description',
    price: 12.5, is_hidden: true, sort_order: 3, change_cutoff_hours: 6, manifest_locked: true,
  });

  const ferries = new FerryPage(authedPage);
  await ferries.goto(event.eventId);
  await ferries.row('Original boat').getByRole('button', { name: 'Duplicate sailing' }).click();
  const dialog = authedPage.getByRole('dialog');
  await expect(dialog.getByRole('heading', { name: 'Add Sailing' })).toBeVisible();
  await expect(dialog.getByLabel('Direction')).toHaveValue('Getting back');
  await expect(dialog.getByLabel('Arrival pier')).toHaveValue('North Pier');
  await expect(dialog.getByLabel('Departure time')).toHaveValue('2035-07-01T10:00');
  await expect(dialog.getByLabel('Arrival time')).toHaveValue('2035-07-01T11:00');
  await expect(dialog.getByLabel('Departing from')).toHaveValue('Island');
  await expect(dialog.getByLabel('Boat name')).toHaveValue('Original boat');
  await expect(dialog.getByLabel('Capacity')).toHaveValue('50');
  await expect(dialog.getByLabel('Staff hold')).toHaveValue('5');
  await expect(dialog.getByLabel('Change cutoff override in hours')).toHaveValue('6');
  await expect(dialog.getByLabel('Lock manifest for buyer changes')).toBeChecked();
  await expect(dialog.getByLabel('Minimum paid passengers')).toHaveValue('10');
  await expect(dialog.getByLabel('Decision deadline')).toHaveValue('2035-06-30T10:00');
  await expect(dialog.getByLabel('Include processing fee in refunds if this sailing is cancelled')).not.toBeChecked();
  await expect(dialog.getByLabel('Refund request window override in hours')).toHaveValue('24');
  await expect(dialog.getByLabel('Description')).toHaveValue('Sailing description');
  await expect(dialog.getByLabel('Price')).toHaveValue('12.5');
  await expect(dialog.getByLabel('Sort order')).toHaveValue('3');
  await expect(dialog.getByLabel('Hidden')).toBeChecked();
  await expect(dialog.getByLabel('Notify booked guests')).toHaveCount(0);
  await expect(dialog.getByText('Booked', { exact: false })).toHaveCount(0);

  await dialog.getByLabel('Boat name').fill('Duplicate boat');
  const created = authedPage.waitForResponse(response =>
    response.request().method() === 'POST' && response.url().endsWith(`/events/${event.eventId}/ferry/sailings`),
  );
  await dialog.getByRole('button', { name: 'Save' }).click();
  const response = await created;
  expect(response.status()).toBe(201);
  const duplicate = (await response.json()).data;
  expect(duplicate.id).not.toBe(source.id);
  expect(duplicate.booked_count).toBe(0);
  expect(duplicate.waitlist_count).toBe(0);
  expect(duplicate.waitlist_hold).toBe(0);
  expect(duplicate.change_cutoff_hours).toBe(6);
  expect(duplicate.manifest_locked).toBe(true);
  await expect(dialog).toBeHidden();
  await expect(ferries.row('Duplicate boat')).toBeVisible();
  const originalResponse = await authedPage.context().request.get(`${base}/sailings/${source.id}`, { headers });
  expect(originalResponse.ok()).toBeTruthy();
  expect((await originalResponse.json()).data).toEqual(source);
});

test('moving a guest defaults to sending updated ferry details', async ({ page, authedPage, api, account, playwright }) => {
  const event = await createLiveEventWithFreeTicket(api, account.organizerId);
  const request = await playwright.request.newContext({
    baseURL: API_BASE_URL,
    ignoreHTTPSErrors: true,
    extraHTTPHeaders: { Authorization: ['Bearer', account.token].join(' '), Accept: 'application/json' },
  });
  const create = async (path: string, data: object) => {
    const response = await request.post(`events/${event.eventId}/${path}`, { data });
    expect(response.ok(), await response.text()).toBeTruthy();
    return (await response.json()).data;
  };
  const pier = await create('ferry/piers', { name: 'North Pier', colour: '#123456', symbol: 'star' });
  for (const boat of ['First boat', 'Second boat']) {
    await create('ferry/sailings', {
      direction: 'OUTBOUND', departs_at: '2035-07-01 10:00:00', departure_pier_id: pier.id,
      arrival_label: 'Island', boat_name: boat, capacity: 5, staff_hold: 0,
    });
  }
  await request.dispose();

  const checkout = new CheckoutPage(page);
  await checkout.gotoPublicEvent(event.eventId, event.slug);
  await checkout.setFirstProductQuantity(1);
  await checkout.continueToCheckout();
  await checkout.fillOrderAndAttendees({ firstName: 'Ferry', lastName: 'Guest', email: uniqueEmail('move-ferry') }, 1);
  await page.getByRole('radio', { name: /First boat/ }).check();
  await checkout.completeFreeOrder();

  const ferries = new FerryPage(authedPage);
  await ferries.goto(event.eventId);
  await ferries.row('First boat').getByRole('button', { name: 'Ferry bookings' }).click();
  const dialog = authedPage.getByRole('dialog');
  await dialog.getByRole('button', { name: 'Move booking' }).click();
  const notify = dialog.getByLabel('Resend updated email to guest');
  await expect(notify).toBeChecked();
  await notify.uncheck();
  await dialog.getByRole('button', { name: 'Cancel' }).click();
  await dialog.getByRole('button', { name: 'Move booking' }).click();
  await expect(notify).toBeChecked();
  await notify.uncheck();
  await dialog.getByLabel('Target sailing').click();
  await authedPage.getByRole('option').first().click();
  const uncheckedMove = authedPage.waitForRequest(req => req.method() === 'PUT' && /\/ferry\/bookings\/\d+\/move$/.test(req.url()));
  await dialog.locator('form').getByRole('button', { name: 'Move booking' }).click();
  expect((await uncheckedMove).postDataJSON().notify_guest).toBe(false);
  await expect(notify).toHaveCount(0);
  await dialog.getByRole('button', { name: 'Close' }).click();

  await ferries.row('Second boat').getByRole('button', { name: 'Ferry bookings' }).click();
  await dialog.getByRole('button', { name: 'Move booking' }).click();
  await expect(notify).toBeChecked();
  await dialog.getByLabel('Target sailing').click();
  await authedPage.getByRole('option').first().click();
  const checkedMove = authedPage.waitForRequest(req => req.method() === 'PUT' && /\/ferry\/bookings\/\d+\/move$/.test(req.url()));
  await dialog.locator('form').getByRole('button', { name: 'Move booking' }).click();
  expect((await checkedMove).postDataJSON().notify_guest).toBe(true);
  await expect(notify).toHaveCount(0);
});

test('an organizer manages an event ferry sailing', async ({ authedPage, api, account }) => {
  const event = await createDraftEvent(api, account.organizerId);
  const sourceEvent = await createDraftEvent(api, account.organizerId);
  const pier = uniqueName('Pier');
  const editedPier = uniqueName('Edited Pier');
  const boat = uniqueName('Ferry');
  const sourcePier = uniqueName('Source Pier');
  const sourceBoat = uniqueName('Source Ferry');
  const ferries = new FerryPage(authedPage);

  await ferries.goto(event.eventId);
  await expect(authedPage.getByRole('heading', { name: 'Getting there' })).toBeVisible();
  await expect(authedPage.getByRole('heading', { name: 'Getting back' })).toBeVisible();
  await ferries.addPier(pier);
  await ferries.editPier(pier, editedPier);
  await expect(ferries.row(editedPier)).toBeVisible();

  const sailing = ferries.row(boat);
  const invalidSailing = await authedPage.context().request.post(
    `${API_BASE_URL}events/${event.eventId}/ferry/sailings`,
    {
      headers: { Accept: 'application/json', Authorization: 'Bearer ' + account.token },
      data: {
        direction: 'OUTBOUND',
        departs_at: '2035-06-14T09:00:00Z',
        departure_pier_id: 1,
        arrival_label: 'Island',
        capacity: 50,
        staff_hold: 51,
      },
    },
  );
  expect(invalidSailing.status()).toBe(422);
  expect((await invalidSailing.json()).errors).toHaveProperty('staff_hold');

  const sailingDialog = await ferries.openOutboundSailing();
  await ferries.fillOutboundSailing(sailingDialog, editedPier, boat, '10');
  await sailingDialog.getByLabel('Arriving at').clear();
  await sailingDialog.getByRole('button', { name: 'Save' }).click();
  await expect(sailingDialog).toBeHidden();

  await expect(sailing).toContainText(editedPier);
  await expect(sailing).toContainText('TBC');
  await expect(sailing).toContainText('Staff hold: 10');
  await expect(sailing).toContainText('Bookable capacity: 40');
  await expect(sailing).toContainText('Included');
  await expect(sailing).toContainText(`Departing from:`);
  await expect(sailing).not.toContainText('Arriving at:');

  await authedPage.reload();
  await expect(sailing).toContainText('Bookable capacity: 40');
  await sailing.getByRole('button', { name: 'Edit sailing' }).click();
  const dialog = authedPage.getByRole('dialog');
  await expect(dialog.getByLabel('Notify booked guests')).not.toBeChecked();
  await dialog.getByLabel('Staff hold').fill('15');
  await dialog.getByLabel('Hidden').check();
  const uncheckedUpdate = authedPage.waitForRequest(request =>
    request.method() === 'PUT' && /\/ferry\/sailings\/\d+$/.test(request.url()),
  );
  await dialog.getByRole('button', { name: 'Save' }).click();
  expect((await uncheckedUpdate).postDataJSON().notify_guests).toBe(false);
  await expect(dialog).toBeHidden();
  await expect(sailing).toContainText('Bookable capacity: 35');
  await expect(sailing).toContainText('Hidden');

  await sailing.getByRole('button', { name: 'Edit sailing' }).click();
  await expect(dialog.getByLabel('Notify booked guests')).not.toBeChecked();
  await dialog.getByLabel('Notify booked guests').check();
  const checkedUpdate = authedPage.waitForRequest(request =>
    request.method() === 'PUT' && /\/ferry\/sailings\/\d+$/.test(request.url()),
  );
  await dialog.getByRole('button', { name: 'Save' }).click();
  expect((await checkedUpdate).postDataJSON().notify_guests).toBe(true);
  await expect(dialog).toBeHidden();

  await sailing.getByRole('button', { name: 'Delete sailing' }).click();
  await authedPage.getByRole('dialog').getByRole('button', { name: 'Confirm' }).click();
  await expect(sailing).toHaveCount(0);

  await authedPage.getByRole('button', { name: 'Add Sailing' }).nth(1).click();
  const returnDialog = authedPage.getByRole('dialog');
  await returnDialog.getByLabel('Arrival pier').click();
  await authedPage.getByRole('option', { name: editedPier }).click();
  await returnDialog.getByLabel('Departure time').fill('2035-06-14T12:00');
  await returnDialog.getByLabel('Departing from').fill('Island');
  await returnDialog.getByLabel('Boat name').fill(boat);
  await returnDialog.getByRole('button', { name: 'Save' }).click();
  await expect(returnDialog).toBeHidden();
  await expect(sailing).toContainText('Departing from: Island');
  await expect(sailing).toContainText(`Arriving at:`);
  await sailing.getByRole('button', { name: 'Edit sailing' }).click();
  await expect(returnDialog.getByLabel('Arrival pier')).toBeVisible();
  await expect(returnDialog.getByLabel('Notify booked guests')).not.toBeChecked();
  await returnDialog.getByLabel('Departing from').clear();
  await returnDialog.getByRole('button', { name: 'Save' }).click();
  await expect(returnDialog).toBeHidden();
  await expect(sailing).not.toContainText('Departing from:');
  await sailing.getByRole('button', { name: 'Delete sailing' }).click();
  await authedPage.getByRole('dialog').getByRole('button', { name: 'Confirm' }).click();
  await expect(sailing).toHaveCount(0);

  await ferries.goto(sourceEvent.eventId);
  await ferries.addPier(sourcePier);
  await ferries.addOutboundSailing(sourcePier, sourceBoat);

  await ferries.goto(event.eventId);
  await ferries.copyFromEvent(sourceEvent.title, 2);
  const copiedSailing = ferries.row(sourceBoat);
  await expect(copiedSailing).toContainText(sourcePier);
  await expect(copiedSailing).toContainText('Jun 16, 2035');
});
