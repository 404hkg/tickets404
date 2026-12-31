import { test, expect } from '../../fixtures';
import { createCompletedOrder, createLiveEventWithFreeTicket } from '../../api/factory';

test.describe('attendee ticket page', () => {
  test('an attendee views their ticket page', async ({ page, api, account, publicApi }) => {
    const event = await createLiveEventWithFreeTicket(api, account.organizerId);
    const order = await createCompletedOrder(publicApi, event, {
      buyerFirstName: 'Ticketed',
      buyerLastName: 'Guest',
    });

    await page.goto(`/product/${event.eventId}/${order.attendees[0].shortId}`);
    await page.waitForLoadState('networkidle');

    await expect(page.getByRole('heading', { name: `Your ticket for ${event.title}` })).toBeVisible();
    await expect(page.getByText('Ticketed Guest')).toBeVisible();
  });

  test('an attendee views the printable ticket page', async ({ page, api, account, publicApi }) => {
    const event = await createLiveEventWithFreeTicket(api, account.organizerId);
    const order = await createCompletedOrder(publicApi, event, {
      buyerFirstName: 'Printable',
      buyerLastName: 'Guest',
    });

    await page.goto(`/product/${event.eventId}/${order.attendees[0].shortId}/print`);
    await page.waitForLoadState('networkidle');

    await expect(page.getByRole('heading', { name: `Ticket for ${event.title}` })).toBeVisible();
    await expect(page.getByText('Printable Guest')).toBeVisible();
  });

  test('ticket and print show a date only and prioritize the outbound ferry', async ({ page, api, account, publicApi }) => {
    const event = await createLiveEventWithFreeTicket(api, account.organizerId);
    await api.updateEventSettings(event.eventId, {ticket_design_settings: {date_display_mode: 'DATE_ONLY'}});
    const order = await createCompletedOrder(publicApi, event);
    const shortId = order.attendees[0].shortId;
    await page.route(url => url.pathname.endsWith(`/events/${event.eventId}/attendees/${shortId}`), async route => {
      const response = await route.fetch();
      const body = await response.json();
      const pier = {name: 'North Pier', colour: '#123456', symbol: 'star', is_tbc: true};
      body.data.ferry_bookings = [
        {direction: 'RETURN', sailing_id: 2, departure_pier: pier, departs_at: '2030-07-02T10:00:00Z', arrives_at: null, arrival_label: 'Island', boat_name: null, price: 0},
        {direction: 'OUTBOUND', sailing_id: 1, departure_pier: pier, departs_at: '2030-07-01T10:00:00Z', arrives_at: '2030-07-01T11:00:00Z', arrival_label: 'Island', boat_name: 'Sea Star', price: 0},
      ];
      await route.fulfill({response, json: body});
    });
    await page.addInitScript(() => { window.print = () => {}; });

    for (const suffix of ['', '/print']) {
      await page.goto(`/product/${event.eventId}/${shortId}${suffix}`);
      const ticket = page.getByRole('article');
      const date = ticket.locator('dt').filter({hasText: /^Date$/});
      await expect(date).toBeVisible();
      await expect(date.locator('..').locator('dd').first()).not.toContainText(/:\d{2}/);
      await expect(ticket.getByText('Date & Time', {exact: true})).toHaveCount(0);

      const outbound = ticket.locator('div').filter({has: ticket.getByText('Outbound ferry', {exact: true})}).filter({hasText: 'North Pier'}).last();
      const returning = ticket.locator('div').filter({has: ticket.getByText('Return ferry', {exact: true})}).filter({hasText: 'North Pier'}).last();
      await expect(outbound).toContainText('Sea Star');
      await expect(outbound).toContainText('TBC');
      await expect(returning).toContainText('Island');
      expect(await outbound.evaluate(element => element.nextElementSibling?.textContent)).toContain('Return ferry');
      expect(await outbound.locator('p').first().evaluate(element => parseFloat(getComputedStyle(element).fontSize)))
        .toBeGreaterThan(await returning.locator('p').first().evaluate(element => parseFloat(getComputedStyle(element).fontSize)));
    }
  });
});
