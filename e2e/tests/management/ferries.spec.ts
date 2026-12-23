import { test, expect } from '../../fixtures';
import { createDraftEvent } from '../../api/factory';
import { FerryPage } from '../../pages/ferry.page';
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
  const sailingDialog = await ferries.openOutboundSailing();
  await ferries.fillOutboundSailing(sailingDialog, editedPier, boat, '51');
  await sailingDialog.getByRole('button', { name: 'Save' }).click();
  await expect(sailingDialog.getByText('Staff hold must be between 0 and capacity')).toBeVisible();
  await sailingDialog.getByLabel('Staff hold').fill('10');
  await sailingDialog.getByRole('button', { name: 'Save' }).click();
  await expect(sailingDialog).toBeHidden();

  await expect(sailing).toContainText(editedPier);
  await expect(sailing).toContainText('TBC');
  await expect(sailing).toContainText('Staff: 10');
  await expect(sailing).toContainText('Guest seats: 40');
  await expect(sailing).toContainText('Included');

  await authedPage.reload();
  await expect(sailing).toContainText('Guest seats: 40');
  await sailing.getByRole('button', { name: 'Edit sailing' }).click();
  const dialog = authedPage.getByRole('dialog');
  await dialog.getByLabel('Staff hold').fill('15');
  await dialog.getByLabel('Hidden').check();
  await dialog.getByRole('button', { name: 'Save' }).click();
  await expect(dialog).toBeHidden();
  await expect(sailing).toContainText('Guest seats: 35');
  await expect(sailing).toContainText('Hidden');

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
