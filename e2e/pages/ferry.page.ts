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
    await dialog.getByLabel('Name').fill(name);
    await dialog.getByLabel('Symbol').click();
    await this.page.getByRole('option', { name: 'Triangle' }).click();
    await dialog.getByLabel('To be confirmed').check();
    await dialog.getByRole('button', { name: 'Save' }).click();
    await dialog.waitFor({ state: 'hidden' });
  }

  async editPier(name: string, updatedName: string): Promise<void> {
    const pierRow = this.row(name);
    await pierRow.getByRole('button', { name: 'Edit pier' }).click();
    const dialog = this.page.getByRole('dialog');
    await dialog.getByLabel('Name').fill(updatedName);
    await dialog.getByRole('button', { name: 'Save' }).click();
    await dialog.waitFor({ state: 'hidden' });
  }

  async openOutboundSailing(): Promise<Locator> {
    await this.page.getByRole('button', { name: 'Add Sailing' }).first().click();
    return this.page.getByRole('dialog');
  }

  async fillOutboundSailing(dialog: Locator, pier: string, boat: string, staffHold: string): Promise<void> {
    await dialog.getByLabel('Departure pier').click();
    await this.page.getByRole('option', { name: pier }).click();
    await dialog.getByLabel('Departure time').fill('2035-06-14T09:00');
    await dialog.getByLabel('Arrival label').fill('Island');
    await dialog.getByLabel('Boat name').fill(boat);
    await dialog.getByLabel('Capacity').fill('50');
    await dialog.getByLabel('Staff hold').fill(staffHold);
  }

  async addOutboundSailing(pier: string, boat: string): Promise<void> {
    const dialog = await this.openOutboundSailing();
    await this.fillOutboundSailing(dialog, pier, boat, '10');
    await dialog.getByRole('button', { name: 'Save' }).click();
    await dialog.waitFor({ state: 'hidden' });
  }

  async copyFromEvent(sourceEvent: string, daysShift: number): Promise<void> {
    await this.page.getByRole('button', { name: 'Copy from event' }).click();
    const dialog = this.page.getByRole('dialog');
    await dialog.getByLabel('Source event').click();
    await this.page.getByRole('option', { name: sourceEvent }).click();
    await dialog.getByLabel('Shift dates by days').fill(String(daysShift));
    await dialog.getByRole('button', { name: 'Copy' }).click();
    await dialog.waitFor({ state: 'hidden' });
  }
}
