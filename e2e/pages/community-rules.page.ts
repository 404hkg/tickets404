import { expect, type Locator, type Page } from '@playwright/test';

export class CommunityRulesPage {
  constructor(private readonly page: Page) {}

  async goto(eventId: number): Promise<void> {
    await this.page.goto(`/manage/event/${eventId}/community-rules`);
  }

  rule(title: string): Locator {
    return this.rows().filter({ hasText: title });
  }

  rows(): Locator {
    return this.page.getByRole('row').filter({
      has: this.page.getByRole('button', { name: 'Edit rule' }),
    });
  }

  confirmationPhrase(): Locator {
    return this.page.getByRole('textbox', { name: /^Confirmation phrase(?:\s*\*)?$/ });
  }

  async setSettings(enabled: boolean, phrase: string): Promise<void> {
    const enabledSwitch = this.page.getByLabel('Enable community rules');
    if (enabled) {
      await enabledSwitch.check();
    } else {
      await enabledSwitch.uncheck();
    }

    await this.confirmationPhrase().fill(phrase);
    const [response] = await Promise.all([
      this.page.waitForResponse(response =>
        response.request().method() === 'PUT' &&
        new URL(response.url()).pathname.endsWith('/community-rules/settings'),
      ),
      this.page.getByRole('button', { name: 'Save settings' }).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    const { data } = await response.json();
    await expect(this.page.getByText(`Rules version: ${data.rules_version}`, { exact: true })).toBeVisible();
  }

  async setPhraseMode(mode: 'One phrase for all rules' | 'Different phrase per rule'): Promise<void> {
    await this.page.getByLabel('Confirmation phrase mode').click();
    await this.page.getByRole('option', { name: mode }).click();
    const [response] = await Promise.all([
      this.page.waitForResponse(response =>
        response.request().method() === 'PUT' &&
        new URL(response.url()).pathname.endsWith('/community-rules/settings'),
      ),
      this.page.getByRole('button', { name: 'Save settings' }).click(),
    ]);
    expect(response.ok(), await response.text()).toBeTruthy();
  }

  async addRule(title: string, body: string, reminder: string): Promise<void> {
    await this.page.getByRole('button', { name: 'Add rule' }).click();
    const dialog = this.page.getByRole('dialog');
    await dialog.getByLabel('Title').fill(title);
    await dialog.getByLabel('Body').fill(body);
    await dialog.getByLabel('Short reminder').fill(reminder);
    await dialog.getByRole('button', { name: 'Save' }).click();
    await dialog.waitFor({ state: 'hidden' });
  }

  async editRule(title: string, newTitle: string, body: string, reminder: string): Promise<void> {
    await this.rule(title).getByRole('button', { name: 'Edit rule' }).click();
    const dialog = this.page.getByRole('dialog');
    await dialog.getByLabel('Title').fill(newTitle);
    await dialog.getByLabel('Body').fill(body);
    await dialog.getByLabel('Short reminder').fill(reminder);
    await dialog.getByRole('button', { name: 'Save' }).click();
    await dialog.waitFor({ state: 'hidden' });
  }

  async moveRuleDown(title: string): Promise<void> {
    await this.rule(title).getByRole('button', { name: 'Move down' }).click();
  }

  async copyFromEvent(sourceEvent: string): Promise<void> {
    await this.page.getByRole('button', { name: 'Copy from event' }).click();
    const dialog = this.page.getByRole('dialog');
    await dialog.getByLabel('Source event').click();
    await this.page.getByRole('option', { name: sourceEvent }).click();
    await dialog.getByRole('button', { name: 'Copy' }).click();
    await dialog.waitFor({ state: 'hidden' });
  }
}
