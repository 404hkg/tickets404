import { test, expect } from '../../fixtures';
import { createDraftEvent } from '../../api/factory';
import { FerryPage } from '../../pages/ferry.page';
import { API_BASE_URL } from '../../utils/env';
import { uniqueName } from '../../utils/unique';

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
