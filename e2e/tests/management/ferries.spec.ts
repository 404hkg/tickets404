import { test, expect } from '../../fixtures';
import { createDraftEvent } from '../../api/factory';
import { FerryPage } from '../../pages/ferry.page';
import { uniqueName } from '../../utils/unique';

test('an organizer manages an event ferry sailing', async ({ authedPage, api, account }) => {
  const event = await createDraftEvent(api, account.organizerId);
  const pier = uniqueName('Pier');
  const boat = uniqueName('Ferry');
  const ferries = new FerryPage(authedPage);

  await ferries.goto(event.eventId);
  await expect(authedPage.getByRole('heading', { name: 'Getting there' })).toBeVisible();
  await expect(authedPage.getByRole('heading', { name: 'Getting back' })).toBeVisible();
  await ferries.addPier(pier);
  await ferries.addOutboundSailing(pier, boat);

  const sailing = ferries.row(boat);
  await expect(sailing).toContainText(pier);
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
});
