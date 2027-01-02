import {test, expect} from '../../fixtures';
import {createLiveEventWithFreeTicket, createLiveEventWithPaidTicket, enableOfflinePayments, setAttendeeDetailsCollection} from '../../api/factory';
import {CheckoutPage} from '../../pages/checkout.page';
import {CommunityRulesPage} from '../../pages/community-rules.page';
import {API_BASE_URL} from '../../utils/env';
import {uniqueEmail} from '../../utils/unique';

test('shows compact ferry cards, pending details, return wording and direction-specific prices', async ({page, api, account, playwright}) => {
  const event = await createLiveEventWithFreeTicket(api, account.organizerId);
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
  const north = await create('ferry/piers', {
    name: 'North Pier', colour: '#123456', symbol: 'circle', short_description: 'Use the North Pier entrance.',
  });
  const south = await create('ferry/piers', {name: 'South Pier', colour: '#123456', symbol: 'triangle'});
  const east = await create('ferry/piers', {name: 'East Pier', colour: '#123456', symbol: 'circle'});
  const home = await create('ferry/piers', {name: 'Home Pier', colour: '#123456', symbol: 'star'});
  const settings = await request.put(`events/${event.eventId}/ferry/refund-window`, {data: {refund_window_hours: 36}});
  expect(settings.ok(), await settings.text()).toBeTruthy();
  await create('ferry/sailings', {
    direction: 'OUTBOUND', departure_pier_id: north.id, departs_at: '2035-07-01T10:00:00Z',
    arrives_at: '2035-07-01T11:00:00Z', arrival_label: 'Island', boat_name: 'Confirmed boat',
    capacity: 10, staff_hold: 0, price: 0,
  });
  await create('ferry/sailings', {
    direction: 'OUTBOUND', departure_pier_id: south.id, departs_at: '2035-07-01T12:00:00Z',
    arrives_at: '2035-07-01T13:00:00Z', arrival_label: 'Island', boat_name: 'Pending boat',
    capacity: 10, staff_hold: 0, price: 12.5, min_passengers: 6, description: 'Read details at https://example.com/ferry',
    confirmation_deadline_at: '2035-06-30T10:00:00Z', refund_window_hours: 12,
  });
  await create('ferry/sailings', {
    direction: 'OUTBOUND', departure_pier_id: east.id, departs_at: '2035-07-01T14:00:00Z',
    capacity: 10, staff_hold: 0, min_passengers: 6, confirmation_deadline_at: '2035-06-30T10:00:00Z',
  });
  await create('ferry/sailings', {
    direction: 'RETURN', departure_pier_id: home.id, departs_at: '2035-07-02T10:00:00Z',
    arrives_at: '2035-07-02T11:00:00Z', arrival_label: 'Island', capacity: 10, staff_hold: 0, price: 0,
  });
  await request.dispose();

  const checkout = new CheckoutPage(page);
  await checkout.gotoPublicEvent(event.eventId, event.slug);
  await checkout.setFirstProductQuantity(1);
  await checkout.continueToCheckout();
  await checkout.fillOrderAndAttendees({firstName: 'Ferry', lastName: 'Buyer', email: uniqueEmail('ferry-cards')}, 1);

  const confirmed = page.getByRole('radio', {name: /North Pier/});
  const pending = page.getByRole('radio', {name: /South Pier/});
  const returnSailing = page.getByRole('radio', {name: /Home Pier/});
  const cardFor = (radio: typeof confirmed) => radio.locator('xpath=ancestor::div[contains(concat(" ", normalize-space(@class), " "), " mantine-Card-root ")]');
  const confirmedCard = cardFor(confirmed);
  const pendingCard = cardFor(pending);
  const returnCard = cardFor(returnSailing);

  await expect(confirmedCard).toContainText('Included');
  await expect(pendingCard).toContainText(/12[.,]50/);
  await expect(returnCard).not.toContainText('Included');
  await expect(returnSailing).toHaveAccessibleName(/To.*Home Pier · departs island .+/);
  await expect(confirmed).not.toHaveAccessibleName(/departs island/);
  await expect(confirmedCard).not.toContainText('Est. arrival');
  await expect(confirmedCard).not.toContainText('seats remaining');
  await expect(confirmedCard).not.toContainText('Confirmed boat');
  await expect(confirmedCard).toContainText('Use the North Pier entrance.');
  await expect(pendingCard).toContainText('Pending');
  await expect(pendingCard).toHaveCSS('border-top-style', 'dashed');
  await expect(pendingCard).toHaveCSS('opacity', '0.72');
  await expect(pendingCard).not.toContainText('Pending minimum passengers');
  await pendingCard.hover();
  await expect(pendingCard).toHaveCSS('opacity', '1');
  await page.mouse.move(0, 0);
  await expect(pendingCard).toHaveCSS('opacity', '0.72');

  const pendingHelp = page.getByText('What are “pending” sailings?', {exact: true});
  const helpBody = page.getByText(/“Pending” sailings will run if enough guests book before/);
  await expect(pendingHelp).toHaveCount(1);
  await expect(helpBody).toBeHidden();
  await pendingHelp.click();
  await expect(helpBody).toBeVisible();
  await expect(page.getByText(/If minimum passengers are reached before/)).toBeVisible();
  await expect(page.getByText('Refund rules', {exact: true})).toBeVisible();
  await expect(page.getByText(/South Pier.*12 hours/)).toBeVisible();
  await expect(page.getByText(/East Pier.*36 hours/)).toBeVisible();
  await expect(page.getByText(/If you already chose “Refund my ticket if this sailing doesn’t happen”/)).toBeVisible();

  await confirmed.check();
  await expect(confirmedCard).toContainText('Est. arrival');
  await expect(confirmedCard).toContainText('10 seats remaining');
  await expect(confirmedCard).toContainText('Confirmed boat');
  await pending.check();
  await expect(pendingCard).toHaveCSS('opacity', '1');
  await expect(confirmedCard).not.toContainText('Est. arrival');
  await expect(pendingCard).toContainText('Est. arrival');
  await expect(pendingCard).toContainText('Pending minimum passengers: 0 of 6 booked so far');
  await expect(pendingCard).toContainText('Confirm by');
  await expect(pendingCard).toContainText('Pending boat');
  const sailingDetailsLink = pendingCard.getByRole('link', {name: 'https://example.com/ferry'});
  await expect(sailingDetailsLink).toBeVisible();
  await expect(sailingDetailsLink).toHaveAttribute('target', '_blank');
  await expect(sailingDetailsLink).toHaveAttribute('rel', 'noopener noreferrer');
  const missingBackupWarning = page.getByText('Select a backup sailing or refund option for each pending ferry above to continue.');
  await expect(missingBackupWarning).toBeVisible();
  await page.getByRole('combobox', {name: 'If the sailing cancels'}).click();
  await page.getByRole('option', {name: "Refund my ticket if this sailing doesn't happen"}).click();
  await expect(missingBackupWarning).toHaveCount(0);
});

for (const collection of ['PER_TICKET', 'PER_ORDER'] as const) {
  for (const mode of ['buyer', 'names', 'emails'] as const) {
    test(`group checkout uses ${mode} details with ${collection} collection`, async ({page, api, account, playwright}) => {
      const event = await createLiveEventWithFreeTicket(api, account.organizerId);
      await setAttendeeDetailsCollection(api, event.eventId, collection);
      await api.createQuestion(event.eventId, {
        title: 'Meal preference', type: 'SINGLE_LINE_TEXT', belongs_to: 'PRODUCT',
        product_ids: [event.productId], required: true, is_hidden: false,
      });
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
      const pier = await create('ferry/piers', {name: 'North Pier', colour: '#123456', symbol: 'star'});
      const sailing = await create('ferry/sailings', {
        direction: 'OUTBOUND', departs_at: '2030-07-01 10:00:00', departure_pier_id: pier.id,
        arrival_label: 'Island', boat_name: 'Group boat', capacity: 2, staff_hold: 0, price: 0,
      });
      const buyerEmail = uniqueEmail('group-buyer');
      const guestEmails = [uniqueEmail('group-alex'), uniqueEmail('group-sam')];
      const checkout = new CheckoutPage(page);
      await checkout.gotoPublicEvent(event.eventId, event.slug);
      await checkout.setFirstProductQuantity(2);
      await checkout.continueToCheckout();
      await checkout.fillOrderDetails({firstName: 'Ferry', lastName: 'Buyer', email: buyerEmail});
      await expect(page.getByRole('radio', {name: /North Pier/})).toBeVisible();
      await expect(page.getByText('Arrival times are estimates only and depend on boarding progress and sea conditions.')).toHaveCount(0);
      const individual = page.getByLabel('Add names for each guest');
      const individualEmails = page.getByLabel("Send tickets to each guest's own email");
      await expect(individual).not.toBeChecked();
      await expect(individualEmails).toHaveCount(0);
      await expect(page.getByLabel(/^First Name/)).toHaveCount(1);
      if (mode !== 'buyer') {
        await individual.check();
        await expect(individualEmails).not.toBeChecked();
        await expect(page.getByLabel(/^First Name/).nth(1)).toHaveValue('Ferry');
        await expect(page.getByLabel(/^Last Name/).nth(1)).toHaveValue('Buyer');
        await expect(page.getByLabel(/^Email Address/)).toHaveCount(1);
        await expect(page.getByLabel(/^Confirm Email Address/)).toHaveCount(1);
        if (mode === 'names') {
          await individualEmails.check();
          await expect(page.getByLabel(/^Email Address/).nth(1)).toHaveValue(buyerEmail);
          await expect(page.getByLabel(/^Confirm Email Address/).nth(1)).toHaveValue(buyerEmail);
          await page.getByLabel(/^Email Address/).nth(1).fill(guestEmails[0]);
          await page.getByLabel(/^Confirm Email Address/).nth(1).fill(guestEmails[1]);
          await individualEmails.uncheck();
          await expect(page.getByLabel(/^Email Address/)).toHaveCount(1);
        }
        if (mode === 'emails') {
          await individualEmails.check();
          await expect(page.getByLabel(/^Email Address/).nth(1)).toHaveValue(buyerEmail);
          await expect(page.getByLabel(/^Confirm Email Address/).nth(1)).toHaveValue(buyerEmail);
          await individual.uncheck();
          await expect(individualEmails).toHaveCount(0);
          await individual.check();
          await expect(individualEmails).not.toBeChecked();
          await individualEmails.check();
        }
        for (const [index, [first, last]] of [['Alex', 'Chan'], ['Sam', 'Lee']].entries()) {
          await page.getByLabel(/^First Name/).nth(index + 1).fill(first);
          await page.getByLabel(/^Last Name/).nth(index + 1).fill(last);
          if (mode === 'emails') {
            await page.getByLabel(/^Email Address/).nth(index + 1).fill(guestEmails[index]);
            await page.getByLabel(/^Confirm Email Address/).nth(index + 1).fill(guestEmails[index]);
          }
        }
      }
      await page.getByLabel(/^Meal preference/).nth(0).fill('Vegetarian');
      await page.getByLabel(/^Meal preference/).nth(1).fill('Vegan');
      await page.getByLabel('Same boats for everyone in my group').uncheck();
      await expect(page.getByText('Total assigned: 0 / 2', {exact: true})).toBeVisible();
      const addSeat = page.getByRole('button', {name: /^Add a seat on North Pier/});
      await addSeat.click();
      await addSeat.click();
      await expect(page.getByText('Total assigned: 2 / 2', {exact: true})).toBeVisible();
      await expect(page.getByText(mode === 'buyer' ? 'Ferry Buyer, Ferry Buyer – Guest 2' : 'Alex Chan, Sam Lee', {exact: true})).toBeVisible();
      if (mode === 'emails') {
        await page.getByLabel(/^Confirm Email Address/).nth(1).fill(guestEmails[1]);
        await page.getByRole('button', {name: 'Complete Order'}).click();
        await expect(page.getByText('Email addresses do not match')).toBeVisible();
        await page.getByLabel(/^Confirm Email Address/).nth(1).fill(guestEmails[0]);
      }
      const completed = page.waitForRequest(request => request.method() === 'PUT' && /\/public\/events\/\d+\/order\/[^/]+$/.test(new URL(request.url()).pathname));
      await checkout.completeFreeOrder();
      const payload = (await completed).postDataJSON();
      expect(payload.products.map((product: {questions: {response: {answer: string}}[]}) => product.questions[0].response.answer))
        .toEqual(['Vegetarian', 'Vegan']);
      expect(payload.products.map((product: {first_name: string; last_name: string; email: string; email_confirmation: string}) =>
        [product.first_name, product.last_name, product.email, product.email_confirmation]))
        .toEqual(mode === 'buyer'
          ? [['Ferry', 'Buyer', buyerEmail, buyerEmail], ['Ferry', 'Buyer – Guest 2', buyerEmail, buyerEmail]]
          : [['Alex', 'Chan', mode === 'emails' ? guestEmails[0] : buyerEmail, mode === 'emails' ? guestEmails[0] : buyerEmail],
            ['Sam', 'Lee', mode === 'emails' ? guestEmails[1] : buyerEmail, mode === 'emails' ? guestEmails[1] : buyerEmail]]);
      const response = await request.get(`events/${event.eventId}/ferry/sailings/${sailing.id}/bookings`);
      expect(response.ok(), await response.text()).toBeTruthy();
      const bookings = (await response.json()).data;
      expect(bookings.map((booking: {attendee_name: string; email: string}) => [booking.attendee_name, booking.email]))
        .toEqual(mode === 'buyer'
          ? [['Ferry Buyer', buyerEmail], ['Ferry Buyer – Guest 2', buyerEmail]]
          : [['Alex Chan', mode === 'emails' ? guestEmails[0] : buyerEmail], ['Sam Lee', mode === 'emails' ? guestEmails[1] : buyerEmail]]);
      const csv = await request.get(`events/${event.eventId}/ferry/sailings/${sailing.id}/bookings/export`);
      expect(csv.ok()).toBeTruthy();
      expect(await csv.text()).toContain(mode === 'buyer' ? buyerEmail : 'Alex Chan');
      await request.dispose();
    });
  }
}

for (const mode of ['names', 'emails', 'emails-only'] as const) {
  test(`preserves ${mode} when editing group ferry selections`, async ({page, api, account, playwright}) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId);
    await enableOfflinePayments(api, event.eventId);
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
    const pier = await create('ferry/piers', {name: 'North Pier', colour: '#123456', symbol: 'star'});
    await create('ferry/sailings', {
      direction: 'OUTBOUND', departs_at: '2030-07-01 10:00:00', departure_pier_id: pier.id,
      arrival_label: 'Island', boat_name: 'Group boat', capacity: 2, staff_hold: 0, price: 0,
    });
    await request.dispose();

    const buyerEmail = uniqueEmail('edit-buyer');
    const guestEmails = [uniqueEmail('edit-alex'), uniqueEmail('edit-sam')];
    const names = mode === 'emails-only' ? [['Ferry', 'Buyer'], ['Ferry', 'Buyer']] : [['Alex', 'Chan'], ['Sam', 'Lee']];
    const checkout = new CheckoutPage(page);
    await checkout.gotoPublicEvent(event.eventId, event.slug);
    await checkout.setFirstProductQuantity(2);
    await checkout.continueToCheckout();
    await checkout.fillOrderDetails({firstName: 'Ferry', lastName: 'Buyer', email: buyerEmail});
    const individual = page.getByLabel('Add names for each guest');
    const individualEmails = page.getByLabel("Send tickets to each guest's own email");
    await individual.check();
    if (mode !== 'names') await individualEmails.check();
    for (const [index, [first, last]] of names.entries()) {
      await page.getByLabel(/^First Name/).nth(index + 1).fill(first);
      await page.getByLabel(/^Last Name/).nth(index + 1).fill(last);
      if (mode !== 'names') {
        await page.getByLabel(/^Email Address/).nth(index + 1).fill(guestEmails[index]);
        await page.getByLabel(/^Confirm Email Address/).nth(index + 1).fill(guestEmails[index]);
      }
    }
    await page.getByRole('radio', {name: /North Pier/}).check();
    await checkout.continueToPayment();
    if (mode === 'names') {
      await page.route(url => /\/public\/events\/\d+\/order\/[^/]+$/.test(url.pathname), async route => {
        const response = await route.fetch();
        const body = await response.json();
        body.data.email = ` ${buyerEmail.toUpperCase()} `;
        body.data.attendees[0].email = ` ${buyerEmail} `;
        await route.fulfill({response, json: body});
      });
    }
    await page.getByRole('link', {name: 'Change: Ferry selections'}).click();
    await expect(individual).toBeChecked();
    if (mode === 'names') {
      await expect(page.getByLabel(/^Email Address/).first()).toHaveValue(buyerEmail.toUpperCase());
      await expect(individualEmails).not.toBeChecked();
      await expect(page.getByLabel(/^Email Address/)).toHaveCount(1);
    } else {
      await expect(individualEmails).toBeChecked();
      for (const [index, email] of guestEmails.entries()) {
        await expect(page.getByLabel(/^Email Address/).nth(index + 1)).toHaveValue(email);
      }
    }
    for (const [index, [first, last]] of names.entries()) {
      await expect(page.getByLabel(/^First Name/).nth(index + 1)).toHaveValue(first);
      await expect(page.getByLabel(/^Last Name/).nth(index + 1)).toHaveValue(last);
    }
  });
}

test('defaults to shared ferry selection for one guest', async ({page, api, account, playwright}) => {
  const event = await createLiveEventWithFreeTicket(api, account.organizerId);
  const request = await playwright.request.newContext({
    baseURL: API_BASE_URL,
    ignoreHTTPSErrors: true,
    extraHTTPHeaders: {Authorization: ['Bearer', account.token].join(' '), Accept: 'application/json'},
  });
  const pierResponse = await request.post(`events/${event.eventId}/ferry/piers`, {data: {
    name: 'North Pier', colour: '#123456', symbol: 'star',
  }});
  expect(pierResponse.ok(), await pierResponse.text()).toBeTruthy();
  const pier = (await pierResponse.json()).data;
  const sailingResponse = await request.post(`events/${event.eventId}/ferry/sailings`, {data: {
    direction: 'OUTBOUND', departs_at: '2030-07-01 10:00:00', departure_pier_id: pier.id,
    arrival_label: 'Island', boat_name: 'Single boat', capacity: 1, staff_hold: 0, price: 0,
  }});
  expect(sailingResponse.ok(), await sailingResponse.text()).toBeTruthy();
  await request.dispose();

  const checkout = new CheckoutPage(page);
  await checkout.gotoPublicEvent(event.eventId, event.slug);
  await checkout.setFirstProductQuantity(1);
  await checkout.continueToCheckout();
  await checkout.fillOrderAndAttendees({firstName: 'Ferry', lastName: 'Buyer', email: uniqueEmail('ferry')}, 1);
  await expect(page.getByLabel('Same boats for everyone in my group')).toHaveCount(0);
  await expect(page.getByText('Guest 1', {exact: true})).toHaveCount(0);
  await page.getByRole('radio', {name: /North Pier/}).check();
  await expect(page.getByRole('button', {name: 'Complete Order'})).toBeEnabled();
});

test('reviews and changes ferry selections before payment', async ({page, api, account, playwright}) => {
    const event = await createLiveEventWithFreeTicket(api, account.organizerId);
    await enableOfflinePayments(api, event.eventId);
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
    for (const [pierName, boat, price] of [['First Pier', 'First boat', 10], ['Second Pier', 'Second boat', 20]] as const) {
      const pier = await create('ferry/piers', {name: pierName, colour: '#123456', symbol: 'star', is_tbc: false});
      await create('ferry/sailings', {
        direction: 'OUTBOUND', departs_at: '2030-07-01 10:00:00',
        departure_pier_id: pier.id, arrival_label: 'Island', boat_name: boat, capacity: 3, staff_hold: 0, price,
      });
    }
    await request.dispose();

    const checkout = new CheckoutPage(page);
    await checkout.gotoPublicEvent(event.eventId, event.slug);
    await checkout.setFirstProductQuantity(1);
    await checkout.continueToCheckout();
    await checkout.fillOrderAndAttendees({firstName: 'Ferry', lastName: 'Buyer', email: uniqueEmail('ferry-edit')}, 1);
    await page.getByRole('radio', {name: /First Pier/}).check();
    await checkout.continueToPayment();
    await expect(page.getByTestId('inline-order-summary')).toContainText(/10[.,]00/);
    await page.getByRole('link', {name: 'Change: Ferry selections'}).click();
    await expect(page.getByRole('radio', {name: /First Pier/})).toBeChecked();
    await page.getByRole('radio', {name: /Second Pier/}).check();
    await checkout.continueToPayment();
    await expect(page.getByTestId('inline-order-summary')).toContainText(/20[.,]00/);
});

test('allows changing an included ferry before paying for a ticket', async ({page, api, account, playwright}) => {
    const event = await createLiveEventWithPaidTicket(api, account.organizerId);
    await enableOfflinePayments(api, event.eventId);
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
    const pier = await create('ferry/piers', {name: 'North Pier', colour: '#123456', symbol: 'star', is_tbc: false});
    await create('ferry/sailings', {
      direction: 'OUTBOUND', departs_at: '2030-07-01 10:00:00',
      departure_pier_id: pier.id, arrival_label: 'Island', boat_name: 'Included boat', capacity: 3, staff_hold: 0, price: 0,
    });
    await request.dispose();

    const checkout = new CheckoutPage(page);
    await checkout.gotoPublicEvent(event.eventId, event.slug);
    await checkout.setFirstProductQuantity(1);
    await checkout.continueToCheckout();
    await checkout.fillOrderAndAttendees({firstName: 'Ferry', lastName: 'Buyer', email: uniqueEmail('ferry-free')}, 1);
    await page.getByRole('radio', {name: /North Pier/}).check();
    await checkout.continueToPayment();
    await expect(page.getByRole('link', {name: 'Change: Ferry selections'})).toBeVisible();
});

test('selects ferries for each guest and agrees to rules before completing the order', async ({page, authedPage, api, account, playwright}) => {
  const event = await createLiveEventWithFreeTicket(api, account.organizerId);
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
  const sailing = async (direction: string, boat: string, capacity: number, price = 0) => {
    const pier = await create('ferry/piers', {name: `${boat} Pier`, colour: '#123456', symbol: 'star', is_tbc: true});
    return create('ferry/sailings', {
      direction, departs_at: '2030-07-01 10:00:00', arrives_at: '2030-07-01 11:00:00',
      departure_pier_id: pier.id, arrival_label: 'Island', boat_name: boat, capacity, staff_hold: 0, price,
    });
  };
  const small = await sailing('OUTBOUND', 'Small boat', 1);
  const large = await sailing('OUTBOUND', 'Large boat', 3);
  const back = await sailing('RETURN', 'Home boat', 3);
  await sailing('RETURN', 'Paid boat', 3, 10);
  const settings = await request.put(`events/${event.eventId}/community-rules/settings`, {
    data: {is_enabled: true, confirmation_phrase: 'Respect the island'},
  });
  expect(settings.ok(), await settings.text()).toBeTruthy();
  const rule = await create('community-rules', {
    title: 'Leave no trace', body: 'Take everything home.', short_reminder: 'Leave no trace',
    is_group_only: false, is_active: true,
  });
  const groupRule = await create('community-rules', {
    title: 'Look after your group', body: 'Tell your friends.', short_reminder: 'Tell your friends',
    is_group_only: true, is_active: true,
  });

  const checkout = new CheckoutPage(page);
  await checkout.gotoPublicEvent(event.eventId, event.slug);
  await checkout.setFirstProductQuantity(2);
  await checkout.continueToCheckout();
  await checkout.fillOrderDetails({firstName: 'Ferry', lastName: 'Buyer', email: uniqueEmail('ferry')});
  const arrivalRemark = page.getByText('Arrival times are estimates only and depend on boarding progress and sea conditions.', {exact: true});
  await expect(arrivalRemark).toHaveCount(1);
  await expect(arrivalRemark).toBeVisible();
  const sameBoats = page.getByLabel('Same boats for everyone in my group');
  await expect(sameBoats).toBeChecked();
  await expect(page.getByRole('radio', {name: /Paid boat Pier/})).toBeEnabled();
  await page.getByRole('radio', {name: /Paid boat Pier/}).check();
  await expect(page.getByTestId('inline-order-summary')).toContainText('Ferry selections');
  await expect(page.getByTestId('inline-order-summary')).toContainText(/20[.,]00/);
  await expect(page.getByRole('radio', {name: /Small boat Pier/})).toBeDisabled();
  await page.getByRole('radio', {name: /Large boat Pier/}).check();
  await page.getByRole('radio', {name: /Home boat Pier/}).check();
  await sameBoats.uncheck();
  await expect(arrivalRemark).toHaveCount(1);
  await page.getByRole('radio', {name: /Small boat Pier/}).first().check();
  await expect(page.getByRole('radio', {name: /Small boat Pier/}).nth(1)).toBeDisabled();
  await sameBoats.check();
  await expect(page.getByRole('radio', {name: /Small boat Pier/})).toBeDisabled();
  await page.getByRole('radio', {name: /Large boat Pier/}).check();
  await page.getByRole('radio', {name: /Home boat Pier/}).check();
  await sameBoats.uncheck();
  await page.getByRole('radio', {name: /Small boat Pier/}).first().check();
  await page.getByRole('button', {name: 'Continue to community rules'}).click();

  await expect(page.getByText('Leave no trace', {exact: true})).toBeVisible();
  await expect(page.getByText('Look after your group', {exact: true})).toBeHidden();
  await expect(page.getByRole('button', {name: 'Next'})).toBeDisabled();
  await page.getByLabel('I agree').check();
  await page.getByRole('button', {name: 'Next'}).click();
  await expect(page.getByText('Look after your group', {exact: true})).toBeVisible();
  await expect(page.getByRole('button', {name: 'Next'})).toBeDisabled();
  await page.getByLabel('I agree').check();
  await page.getByRole('button', {name: 'Next'}).click();
  await expect(page.getByLabel('I agree')).toHaveCount(0);
  await expect(page.getByRole('button', {name: 'Complete Order'})).toBeDisabled();
  await page.getByLabel(/Type the confirmation phrase/).fill('incorrect');
  await expect(page.getByRole('button', {name: 'Complete Order'})).toBeDisabled();
  await page.getByLabel(/Type the confirmation phrase/).fill('  RESPECT THE ISLAND  ');
  await expect(page.getByText('You agree for yourself, and you are responsible for sharing these rules with everyone in your group.')).toBeVisible();
  await expect(page.getByLabel('I will')).not.toBeChecked();
  await expect(page.getByRole('button', {name: 'Complete Order'})).toBeDisabled();
  await page.getByLabel('I will').check();
  await page.getByLabel(/Type the confirmation phrase/).fill('incorrect');
  await expect(page.getByRole('button', {name: 'Complete Order'})).toBeDisabled();
  await page.getByLabel(/Type the confirmation phrase/).fill('  RESPECT THE ISLAND  ');
  await expect(page.getByRole('button', {name: 'Complete Order'})).toBeEnabled();

  const updatedSettings = await request.put(`events/${event.eventId}/community-rules/settings`, {
    data: {is_enabled: true, confirmation_phrase: 'Protect the island'},
  });
  expect(updatedSettings.ok(), await updatedSettings.text()).toBeTruthy();
  await request.dispose();
  await page.route(/\/public\/events\/\d+\/order\/[^/]+$/, route => route.fulfill({
    status: 422,
    json: {message: 'Validation failed', errors: {ferry_sailings: ['This sailing just filled up.']}},
  }), {times: 1});
  const refreshed = page.waitForResponse(response => response.url().includes('/checkout-requirements') && response.ok());
  await page.getByRole('button', {name: 'Complete Order'}).click();
  await refreshed;
  await expect(page.getByRole('alert')).toContainText('This sailing just filled up.');
  await page.getByRole('button', {name: 'Continue to community rules'}).click();
  await expect(page.getByRole('button', {name: 'Next'})).toBeDisabled();
  await page.getByLabel('I agree').check();
  await page.getByRole('button', {name: 'Next'}).click();
  await page.getByLabel('I agree').check();
  await page.getByRole('button', {name: 'Next'}).click();
  await expect(page.getByLabel('I will')).not.toBeChecked();
  await page.getByLabel(/Type the confirmation phrase/).fill('PROTECT THE ISLAND');
  await expect(page.getByRole('button', {name: 'Complete Order'})).toBeDisabled();
  await page.getByLabel('I will').check();

  const completed = page.waitForRequest(request => request.method() === 'PUT' && /\/public\/events\/\d+\/order\/[^/]+$/.test(new URL(request.url()).pathname));
  await checkout.completeFreeOrder();
  const payload = (await completed).postDataJSON();
  expect(payload.products.map((product: {ferry_sailings: object}) => product.ferry_sailings)).toEqual([
    {OUTBOUND: small.id, RETURN: back.id},
    {OUTBOUND: large.id, RETURN: back.id},
  ]);
  expect(payload.community_rules.agreed_rule_ids).toEqual([rule.id, groupRule.id]);
  expect(payload.community_rules.confirmation_phrase.trim()).toBe('PROTECT THE ISLAND');
  expect(await page.getByText(`You're going to ${event.title}`).isVisible()).toBeTruthy();

  await authedPage.goto(`/manage/event/${event.eventId}/ferry`);
  const smallRow = authedPage.getByRole('row').filter({hasText: 'Small boat'});
  await expect(smallRow).toContainText('Booked: 1');
  await smallRow.getByRole('button', {name: 'Edit sailing'}).click();
  const dialog = authedPage.getByRole('dialog');
  const save = dialog.getByRole('button', {name: 'Save'});
  await expect(dialog).toContainText('Booked: 1');
  await expect(dialog).toContainText('Bookable capacity: 1');
  await dialog.getByLabel('Staff hold').fill('1');
  await expect(dialog.getByRole('alert')).toContainText('Overbooked by 1 seat(s): 1 already booked, only 0 bookable.');
  await expect(save).toBeDisabled();
  await dialog.getByLabel('Capacity').fill('2');
  await expect(dialog.getByRole('alert')).toHaveCount(0);
  await expect(save).toBeEnabled();
  await dialog.getByLabel('Capacity').fill('1');
  await expect(save).toBeDisabled();
  await dialog.getByLabel('Staff hold').fill('0');
  await expect(dialog.getByRole('alert')).toHaveCount(0);
  await expect(save).toBeEnabled();
  await dialog.getByLabel('Capacity').fill('2');
  await dialog.getByLabel('Staff hold').fill('1');
  await save.click();
  await expect(dialog).toBeHidden();

  const organizerRequest = await playwright.request.newContext({
    baseURL: API_BASE_URL,
    ignoreHTTPSErrors: true,
    extraHTTPHeaders: {Authorization: ['Bearer', account.token].join(' '), Accept: 'application/json'},
  });
  const bookings = await organizerRequest.get(`events/${event.eventId}/ferry/sailings/${large.id}/bookings`);
  expect(bookings.ok(), await bookings.text()).toBeTruthy();
  const bookingId = (await bookings.json()).data[0].id;
  const moved = await organizerRequest.put(`events/${event.eventId}/ferry/bookings/${bookingId}/move`, {
    data: {target_sailing_id: small.id, allow_overbook: true},
  });
  expect(moved.ok(), await moved.text()).toBeTruthy();
  await organizerRequest.dispose();
  await authedPage.reload();
  await expect(smallRow).toContainText('Overbooked');
  await expect(smallRow.getByLabel('Sailing occupancy')).toHaveCount(0);
});

for (const mode of ['SINGLE', 'PER_RULE'] as const) {
    test(`checkout handles quiz and existing community rules in ${mode} mode`, async ({page, api, account, playwright}) => {
      const event = await createLiveEventWithFreeTicket(api, account.organizerId);
      const request = await playwright.request.newContext({
        baseURL: API_BASE_URL,
        ignoreHTTPSErrors: true,
        extraHTTPHeaders: {Authorization: ['Bearer', account.token].join(' '), Accept: 'application/json'},
      });
      const createRule = async (data: object) => {
        const response = await request.post(`events/${event.eventId}/community-rules`, {data});
        expect(response.ok(), await response.text()).toBeTruthy();
        return (await response.json()).data;
      };
      const quiz = await createRule({
        title: 'Leave no trace', body: 'Take everything home.', short_reminder: 'Leave no trace',
        is_group_only: false, is_active: true, quiz_question: 'Where does litter go?',
        quiz_options: ['On the ground', 'In the bin'], quiz_correct_answer: 1,
      });
      const ordinary = await createRule({
        title: 'Protect wildlife', body: 'Give animals space.', short_reminder: 'Give animals space',
        is_group_only: false, is_active: true, confirmation_phrase: 'Give them space',
      });
      const group = await createRule({
        title: 'Look after your group', body: 'Tell your friends.', short_reminder: 'Tell your friends',
        is_group_only: true, is_active: true,
      });
      const settings = await request.put(`events/${event.eventId}/community-rules/settings`, {
        data: {is_enabled: true, confirmation_phrase: 'Respect the island', phrase_mode: mode},
      });
      expect(settings.ok(), await settings.text()).toBeTruthy();
      await request.dispose();

      const checkout = new CheckoutPage(page);
      await checkout.gotoPublicEvent(event.eventId, event.slug);
      await checkout.setFirstProductQuantity(2);
      await checkout.continueToCheckout();
      await checkout.fillOrderDetails({firstName: 'Ferry', lastName: 'Buyer', email: uniqueEmail('rule-quiz')});
      await page.getByRole('button', {name: 'Continue to community rules'}).click();
      await expect(page.getByText('Where does litter go?')).toBeVisible();
      await expect(page.getByRole('button', {name: 'Next'})).toBeDisabled();
      await page.getByRole('radio', {name: 'On the ground'}).check();
      await expect(page.getByText('Not quite. Please try again.')).toBeVisible();
      await expect(page.getByRole('button', {name: 'Next'})).toBeDisabled();
      await page.getByRole('radio', {name: 'In the bin'}).check();
      await expect(page.getByText('Correct answer', {exact: true})).toBeVisible();
      await page.getByRole('button', {name: 'Next'}).click();
      if (mode === 'PER_RULE') {
        await page.getByLabel(/Type the confirmation phrase/).fill('Give them space');
      } else {
        await page.getByLabel('I agree').check();
      }
      await page.getByRole('button', {name: 'Next'}).click();
      await page.getByLabel('I agree').check();
      await page.getByRole('button', {name: 'Next'}).click();
      await page.getByLabel('I will').check();
      if (mode === 'SINGLE') {
        await page.getByLabel(/Type the confirmation phrase/).fill('Respect the island');
      }
      const completed = page.waitForRequest(request => request.method() === 'PUT' && /\/public\/events\/\d+\/order\/[^/]+$/.test(new URL(request.url()).pathname));
      await checkout.completeFreeOrder();
      const payload = (await completed).postDataJSON().community_rules;
      expect(payload.quiz_answers).toEqual({[quiz.id]: 1});
      expect(payload.agreed_rule_ids).toContain(group.id);
      if (mode === 'PER_RULE') expect(payload.rule_confirmation_phrases[ordinary.id]).toBe('Give them space');
      else expect(payload.agreed_rule_ids).toContain(ordinary.id);
      await expect(page.getByText(`You're going to ${event.title}`)).toBeVisible();
    });
}

test('switches phrase modes and checks each applicable rule during checkout', async ({page, authedPage, api, account, playwright}) => {
  const event = await createLiveEventWithFreeTicket(api, account.organizerId);
  const request = await playwright.request.newContext({
    baseURL: API_BASE_URL,
    ignoreHTTPSErrors: true,
    extraHTTPHeaders: {Authorization: ['Bearer', account.token].join(' '), Accept: 'application/json'},
  });
  const createRule = async (data: object) => {
    const response = await request.post(`events/${event.eventId}/community-rules`, {data});
    expect(response.ok(), await response.text()).toBeTruthy();
    return (await response.json()).data;
  };
  const first = await createRule({
    title: 'Leave no trace', body: 'Take everything home.', short_reminder: 'Leave no trace',
    is_group_only: false, is_active: true, confirmation_phrase: 'Keep it clean',
  });
  const second = await createRule({
    title: 'Protect wildlife', body: 'Give animals space.', short_reminder: 'Give animals space',
    is_group_only: false, is_active: true, confirmation_phrase: 'Give them space',
  });
  const group = await createRule({
    title: 'Look after your group', body: 'Tell your friends.', short_reminder: 'Tell your friends',
    is_group_only: true, is_active: true,
  });
  await request.dispose();

  const rules = new CommunityRulesPage(authedPage);
  await rules.goto(event.eventId);
  await rules.setSettings(true, 'Respect the island');
  await rules.setPhraseMode('Different phrase per rule');
  await expect(rules.confirmationPhrase()).toHaveCount(0);
  await rules.setPhraseMode('One phrase for all rules');
  await expect(rules.confirmationPhrase()).toHaveValue('Respect the island');
  await rules.setPhraseMode('Different phrase per rule');

  const checkout = new CheckoutPage(page);
  await checkout.gotoPublicEvent(event.eventId, event.slug);
  await checkout.setFirstProductQuantity(2);
  await checkout.continueToCheckout();
  await checkout.fillOrderDetails({firstName: 'Ferry', lastName: 'Buyer', email: uniqueEmail('rule-phrases')});
  await page.getByRole('button', {name: 'Continue to community rules'}).click();

  await expect(page.getByText('Leave no trace', {exact: true})).toBeVisible();
  await expect(page.getByLabel('I agree')).toHaveCount(0);
  await expect(page.getByRole('button', {name: 'Next'})).toBeDisabled();
  await page.getByLabel(/Type the confirmation phrase/).fill('incorrect');
  await expect(page.getByRole('button', {name: 'Next'})).toBeDisabled();
  await page.getByLabel(/Type the confirmation phrase/).fill('  KEEP IT CLEAN  ');
  await expect(page.getByRole('button', {name: 'Next'})).toBeEnabled();
  await page.getByRole('button', {name: 'Next'}).click();

  await expect(page.getByText('Protect wildlife', {exact: true})).toBeVisible();
  await expect(page.getByLabel('I agree')).toHaveCount(0);
  await expect(page.getByRole('button', {name: 'Next'})).toBeDisabled();
  await page.getByLabel(/Type the confirmation phrase/).fill('  GIVE THEM SPACE  ');
  await expect(page.getByRole('button', {name: 'Next'})).toBeEnabled();
  await page.getByRole('button', {name: 'Next'}).click();

  await expect(page.getByText('Look after your group', {exact: true})).toBeVisible();
  await expect(page.getByLabel(/Type the confirmation phrase/)).toHaveCount(0);
  await expect(page.getByRole('button', {name: 'Next'})).toBeDisabled();
  await page.getByLabel('I agree').check();
  await page.getByRole('button', {name: 'Next'}).click();
  await expect(page.getByLabel(/Type the confirmation phrase/)).toHaveCount(0);
  await expect(page.getByLabel('I will')).not.toBeChecked();
  await expect(page.getByRole('button', {name: 'Complete Order'})).toBeDisabled();
  await page.getByLabel('I will').check();
  await expect(page.getByRole('button', {name: 'Complete Order'})).toBeEnabled();

  const completed = page.waitForRequest(request => request.method() === 'PUT' && /\/public\/events\/\d+\/order\/[^/]+$/.test(new URL(request.url()).pathname));
  await checkout.completeFreeOrder();
  const payload = (await completed).postDataJSON().community_rules;
  expect(payload.agreed_rule_ids).toEqual([group.id]);
  expect(payload.rule_confirmation_phrases[first.id].trim()).toBe('KEEP IT CLEAN');
  expect(payload.rule_confirmation_phrases[second.id].trim()).toBe('GIVE THEM SPACE');
  expect(payload.rule_confirmation_phrases[group.id]).toBeUndefined();
  await expect(page.getByText(`You're going to ${event.title}`)).toBeVisible();
});
