import {test, expect} from '../../fixtures';
import {createLiveEventWithFreeTicket} from '../../api/factory';
import {sendTicketLookupEmail} from '../../api/public-client';
import {CheckoutPage} from '../../pages/checkout.page';
import {API_BASE_URL} from '../../utils/env';
import {uniqueEmail} from '../../utils/unique';

test('a buyer moves from a missed ferry to a vacant sailing', async ({page, api, account, publicApi, mailpit, playwright}) => {
  const event = await createLiveEventWithFreeTicket(api, account.organizerId);
  const buyerEmail = uniqueEmail('ferry-change');
  const request = await playwright.request.newContext({
    baseURL: API_BASE_URL,
    ignoreHTTPSErrors: true,
    extraHTTPHeaders: {Authorization: ['Bearer', account.token].join(' '), Accept: 'application/json'},
  });
  const create = async (path: string, data: object) => {
    const response = await request.post(`events/${event.eventId}/${path}`, {data});
    expect(response.ok(), await response.text()).toBeTruthy();
    return (await response.json()).data;
  };
  const date = (hours: number) => new Date(Date.now() + hours * 3600000).toISOString();
  const pier = await create('ferry/piers', {name: 'North Pier', colour: '#123456', symbol: 'star'});
  const sourceData = {
    direction: 'OUTBOUND', departs_at: date(48), departure_pier_id: pier.id,
    arrival_label: 'Island', boat_name: 'Original ferry', capacity: 5, staff_hold: 0,
  };
  const source = await create('ferry/sailings', sourceData);
  await create('ferry/sailings', {...sourceData, departs_at: date(72), boat_name: 'Full ferry', capacity: 1, staff_hold: 1});

  const checkout = new CheckoutPage(page);
  await checkout.gotoPublicEvent(event.eventId, event.slug);
  await checkout.setFirstProductQuantity(1);
  await checkout.continueToCheckout();
  await checkout.fillOrderAndAttendees({firstName: 'Ferry', lastName: 'Guest', email: buyerEmail}, 1);
  await page.getByRole('radio', {name: /Original ferry/}).check();
  await checkout.completeFreeOrder();

  const update = await request.put(`events/${event.eventId}/ferry/sailings/${source.id}`, {
    data: {...sourceData, departs_at: date(-1)},
  });
  expect(update.ok(), await update.text()).toBeTruthy();

  await sendTicketLookupEmail(publicApi, buyerEmail);
  const lookupUrl = await mailpit.waitForLink(buyerEmail, /my-tickets/, {subjectContains: 'Your Tickets'});
  await page.goto(lookupUrl.href);
  await page.getByRole('button', {name: 'Change ferry sailing'}).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByLabel('Ferry Guest').check();
  await expect(dialog.getByText(/change deadline for your current sailing has passed or it has departed/)).toBeVisible();
  await expect(dialog.getByText('No eligible sailings are available.')).toBeVisible();
  const fullSailing = dialog.getByText('Full · 0 vacant seats').locator('..').locator('..').getByRole('radio');
  await expect(fullSailing).toBeDisabled();
  await expect(dialog.getByRole('button', {name: 'Change ferry sailing'})).toBeDisabled();

  await create('ferry/sailings', {...sourceData, departs_at: date(96), boat_name: 'Vacant ferry', capacity: 5});
  await request.dispose();
  await dialog.getByRole('button', {name: 'Cancel'}).click();
  await page.getByRole('button', {name: 'Change ferry sailing'}).click();
  await dialog.getByLabel('Ferry Guest').check();
  const vacantSailing = dialog.getByText('Available · 5 vacant seats').locator('..').locator('..').getByRole('radio');
  await expect(fullSailing).toBeDisabled();
  await expect(vacantSailing).toBeEnabled();
  await vacantSailing.check();
  await dialog.getByRole('button', {name: 'Change ferry sailing'}).click();
  await expect(page.getByText('Your ferry booking has been updated.')).toBeVisible();
});
