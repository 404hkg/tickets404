import type { Locator, Page } from '@playwright/test';

export class FerryPage {
  constructor(private readonly page: Page) {}

  async goto(eventId: number): Promise<void> {
    await this.page.goto(`/manage/event/${eventId}/ferry`);
  }

  row(text: string): Locator {
    return this.page.getByRole('row').filter({ hasText: text });
  }

  async addPier(name: string): Promise<void> {
    await this.page.getByRole('button', { name: 'Add Pier' }).click();
    const dialog = this.page.getByRole('dialog');
    await dialog.getByLabel('Name', { exact: true }).fill(name);
    await dialog.getByLabel('Symbol').click();
    await this.page.getByRole('option', { name: 'Triangle' }).click();
    await dialog.getByLabel('To be confirmed').check();
    await dialog.getByRole('button', { name: 'Save' }).click();
    await dialog.waitFor({ state: 'hidden' });
  }

  async addOutboundSailing(pier: string, boat: string): Promise<void> {
    await this.page.getByRole('button', { name: 'Add Sailing' }).first().click();
    const dialog = this.page.getByRole('dialog');
    await dialog.getByLabel('Departure pier').click();
    await this.page.getByRole('option', { name: pier }).click();
    await dialog.getByLabel('Departure time').fill('2035-06-14T09:00');
    await dialog.getByLabel('Arrival label').fill('Island');
    await dialog.getByLabel('Boat name').fill(boat);
    await dialog.getByLabel('Capacity').fill('50');
    await dialog.getByLabel('Staff hold').fill('10');
    await dialog.getByRole('button', { name: 'Save' }).click();
    await dialog.waitFor({ state: 'hidden' });
  }
}
