import { expect, test } from '@playwright/test';
import type { APIRequestContext } from '@playwright/test';
import { ApiClient } from '../../api/api-client';

for (const endDate of ['2030-06-14T23:00:00.000000Z', null]) {
  test(`refund policy update preserves occurrence dates with end date ${endDate}`, async () => {
    const calls: { url: string; data?: unknown }[] = [];
    const response = (data?: unknown) => ({
      ok: () => true,
      json: async () => ({ data }),
    });
    const request = {
      get: async (url: string) => {
        calls.push({ url });
        return response(url.endsWith('/occurrences')
          ? [{ start_date: '2030-06-14T19:00:00.000000Z', end_date: endDate }]
          : { type: 'SINGLE' });
      },
      put: async (url: string, options: { data: unknown }) => {
        calls.push({ url, data: options.data });
        return response();
      },
    } as unknown as APIRequestContext;

    await new ApiClient(request).updateRefundPolicy(12, 'Event', 'No refunds', true);

    expect(calls).toEqual([
      { url: 'events/12' },
      { url: 'events/12/occurrences' },
      {
        url: 'events/12',
        data: {
          title: 'Event',
          type: 'SINGLE',
          start_date: '2030-06-14T19:00:00.000000Z',
          end_date: endDate,
          refund_policy: 'No refunds',
          require_refund_policy_acknowledgement: true,
        },
      },
    ]);
  });
}

test('recurring event refund policy update does not alter occurrences', async () => {
  const calls: { url: string; data?: unknown }[] = [];
  const request = {
    get: async (url: string) => {
      calls.push({ url });
      return { ok: () => true, json: async () => ({ data: { type: 'RECURRING' } }) };
    },
    put: async (url: string, options: { data: unknown }) => {
      calls.push({ url, data: options.data });
      return { ok: () => true };
    },
  } as unknown as APIRequestContext;

  await new ApiClient(request).updateRefundPolicy(12, 'Event', null, false);

  expect(calls).toEqual([
    { url: 'events/12' },
    {
      url: 'events/12',
      data: {
        title: 'Event',
        type: 'RECURRING',
        start_date: undefined,
        end_date: undefined,
        refund_policy: null,
        require_refund_policy_acknowledgement: false,
      },
    },
  ]);
});
