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
  await expect(authedPage.getByLabel('Confirmation phrase', { exact: true })).toHaveValue(sourcePhrase);
  await expect(authedPage.getByLabel('Enable community rules')).toBeChecked();
  await expect(targetRules.rows().nth(0)).toContainText(editedRule);
  await expect(targetRules.rows().nth(1)).toContainText(firstRule);
});
