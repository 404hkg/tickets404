import { test, expect } from '../../fixtures';
import { createDraftEvent } from '../../api/factory';
import { CommunityRulesPage } from '../../pages/community-rules.page';
import { uniqueName } from '../../utils/unique';

test('an organizer manages and copies event community rules', async ({ authedPage, api, account }) => {
  const targetEvent = await createDraftEvent(api, account.organizerId);
  const sourceEvent = await createDraftEvent(api, account.organizerId);
  const targetRules = new CommunityRulesPage(authedPage);
  const firstRule = uniqueName('First rule');
  const secondRule = uniqueName('Second rule');
  const editedRule = uniqueName('Edited rule');
  const targetOnlyRule = uniqueName('Target-only rule');
  const targetPhrase = uniqueName('Target phrase');
  const sourcePhrase = uniqueName('Source phrase');

  await targetRules.goto(targetEvent.eventId);
  await targetRules.setSettings(true, targetPhrase);
  await targetRules.addRule(targetOnlyRule, 'This target rule will be replaced.', 'Target-only reminder.');
  await expect(targetRules.rule(targetOnlyRule)).toBeVisible();

  await targetRules.goto(sourceEvent.eventId);
  await targetRules.setSettings(true, sourcePhrase);
  await targetRules.addRule(firstRule, 'First rule body.', 'First reminder.');
  await targetRules.addRule(secondRule, 'Second rule body.', 'Second reminder.');
  await targetRules.editRule(secondRule, editedRule, 'Edited rule body.', 'Edited reminder.');
  await targetRules.moveRuleDown(firstRule);

  const sourceRows = targetRules.rows();
  await expect(sourceRows.nth(0)).toContainText(editedRule);
  await expect(sourceRows.nth(1)).toContainText(firstRule);

  await targetRules.goto(targetEvent.eventId);
  await targetRules.copyFromEvent(sourceEvent.title);

  await expect(targetRules.rule(targetOnlyRule)).toHaveCount(0);
  await expect(targetRules.rule(editedRule)).toContainText('Edited rule body.');
  await expect(targetRules.rule(firstRule)).toContainText('First rule body.');
  await expect(targetRules.confirmationPhrase()).toHaveValue(sourcePhrase);
  await expect(authedPage.getByLabel('Enable community rules')).toBeChecked();
  await expect(targetRules.rows().nth(0)).toContainText(editedRule);
  await expect(targetRules.rows().nth(1)).toContainText(firstRule);
});

test('an organizer creates and edits a multiple-choice rule without losing it when toggling', async ({ authedPage, api, account }) => {
  const event = await createDraftEvent(api, account.organizerId);
  const rules = new CommunityRulesPage(authedPage);
  const title = uniqueName('Quiz rule');
  await rules.goto(event.eventId);
  await authedPage.getByRole('button', {name: 'Add rule'}).click();
  const dialog = authedPage.getByRole('dialog');
  await dialog.getByLabel('Title').fill(title);
  await dialog.getByLabel('Body').fill('Look after the island.');
  await dialog.getByLabel('Short reminder').fill('Look after the island.');
  await dialog.getByLabel('Add a multiple-choice question').check();
  await dialog.getByRole('button', {name: 'Save'}).click();
  await expect(dialog.getByText('Enter 2 to 4 choices.')).toBeVisible();
  await expect(dialog.getByText('Select the correct answer.')).toBeVisible();
  await dialog.getByRole('textbox', {name: /^Question/}).fill('Where should litter go?');
  await dialog.getByRole('textbox', {name: /^Choice 1/}).fill('In the bin');
  await dialog.getByRole('textbox', {name: /^Choice 2/}).fill(' IN THE BIN ');
  await dialog.getByLabel('Mark choice 1 as correct').check();
  await dialog.getByRole('button', {name: 'Save'}).click();
  await expect(dialog.getByText('Choices must be different.')).toBeVisible();
  await dialog.getByRole('textbox', {name: /^Choice 2/}).fill('On the ground');
  await dialog.getByRole('button', {name: 'Add choice'}).click();
  await dialog.getByRole('textbox', {name: /^Choice 3/}).fill('In the sea');
  await dialog.getByLabel('Mark choice 1 as correct').check();
  await dialog.getByRole('button', {name: 'Save'}).click();
  await expect(dialog).toBeHidden();

  await rules.rule(title).getByLabel('Active').uncheck();
  await rules.rule(title).getByLabel('Active').check();
  await rules.rule(title).getByLabel('Group only').check();
  await rules.rule(title).getByLabel('Group only').uncheck();
  await rules.rule(title).getByRole('button', {name: 'Edit rule'}).click();
  await expect(dialog.getByRole('textbox', {name: /^Question/})).toHaveValue('Where should litter go?');
  await expect(dialog.getByRole('textbox', {name: /^Choice 3/})).toHaveValue('In the sea');
  await expect(dialog.getByLabel('Mark choice 1 as correct')).toBeChecked();
  await dialog.getByRole('button', {name: 'Remove choice 2'}).click();
  await dialog.getByLabel('Mark choice 2 as correct').check();
  await dialog.getByRole('button', {name: 'Save'}).click();
  await expect(dialog).toBeHidden();
  await rules.rule(title).getByRole('button', {name: 'Edit rule'}).click();
  await expect(dialog.getByRole('textbox', {name: /^Choice 2/})).toHaveValue('In the sea');
  await expect(dialog.getByLabel('Mark choice 2 as correct')).toBeChecked();
  await dialog.getByLabel('Add a multiple-choice question').uncheck();
  await dialog.getByRole('button', {name: 'Save'}).click();
  await expect(dialog).toBeHidden();
  await rules.rule(title).getByRole('button', {name: 'Edit rule'}).click();
  await expect(dialog.getByLabel('Add a multiple-choice question')).not.toBeChecked();
});
