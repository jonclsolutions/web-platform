/**
 * @file dashboard.models.spec.ts
 * @path src/app/admin/components/dashboard/dashboard.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the pure helpers of the dashboard parts: the change of a metric with
 *   its mood by tone, the small line of a node, the sections of the metrics, the parts of an
 *   admin link, the text of a value (a count or money) and the kind of a log row (colour of the
 *   action in the activity - also the own event types of the applications).
 * @dependencies dashboard.models.ts
 */

import { TrendMetric, activityKind, formatMetricValue, groupMetrics, linkParts, sparklinePoints, trendDelta } from './dashboard.models';

describe('dashboard.models', () => {
  /**
   * @description The change is a rounded percent with its direction; only a metric with a tone
   *   has a mood (up_bad: rising is bad, falling good; up_good the other way round).
   * @input 120 vs 100 neutral; 120 vs 100 up_bad; 80 vs 100 up_bad; 80 vs 100 up_good; 5 vs 0
   *   up_bad; 0 vs 0; 7 vs 7 up_good.
   * @output up 20 neutral; up 20 bad; down -20 good; down -20 bad; new null bad; flat null
   *   neutral; flat 0 neutral.
   */
  it('computes the change and its mood by tone', () => {
    expect(trendDelta({ current_sum: 120, previous_sum: 100, tone: 'neutral' })).toEqual({ pct: 20, direction: 'up', mood: 'neutral' });
    expect(trendDelta({ current_sum: 120, previous_sum: 100, tone: 'up_bad' })).toEqual({ pct: 20, direction: 'up', mood: 'bad' });
    expect(trendDelta({ current_sum: 80, previous_sum: 100, tone: 'up_bad' })).toEqual({ pct: -20, direction: 'down', mood: 'good' });
    expect(trendDelta({ current_sum: 80, previous_sum: 100, tone: 'up_good' })).toEqual({ pct: -20, direction: 'down', mood: 'bad' });
    expect(trendDelta({ current_sum: 5, previous_sum: 0, tone: 'up_bad' })).toEqual({ pct: null, direction: 'new', mood: 'bad' });
    expect(trendDelta({ current_sum: 0, previous_sum: 0, tone: 'neutral' })).toEqual({ pct: null, direction: 'flat', mood: 'neutral' });
    expect(trendDelta({ current_sum: 7, previous_sum: 7, tone: 'up_good' })).toEqual({ pct: 0, direction: 'flat', mood: 'neutral' });
  });

  /**
   * @description The small line spans the 100 × 24 box: the highest value at the top (y 2), zero
   *   at the bottom (y 22); fewer than two values give no line; all zeros stay at the bottom.
   * @input [0, 5, 10]; [3]; [0, 0].
   * @output "0,22 50,12 100,2"; ""; "0,22 100,22".
   */
  it('draws the small line of a node', () => {
    expect(sparklinePoints([0, 5, 10])).toBe('0,22 50,12 100,2');
    expect(sparklinePoints([3])).toBe('');
    expect(sparklinePoints([0, 0])).toBe('0,22 100,22');
  });

  /**
   * @description The metrics are put into their sections in the order of the API; a metric
   *   without a section goes to the section ''.
   * @input a (access), b (data), c (access), d (no section).
   * @output [access: a, c], [data: b], ['': d].
   */
  it('groups the metrics by section', () => {
    const metric = (key: string, group: string | null) => ({ key, group } as TrendMetric);
    const groups = groupMetrics([metric('a', 'access'), metric('b', 'data'), metric('c', 'access'), metric('d', null)]);
    expect(groups.map(g => [g.key, g.metrics.map(m => m.key)])).toEqual([['access', ['a', 'c']], ['data', ['b']], ['', ['d']]]);
  });

  /**
   * @description An admin link is split into the path and its query for routerLink.
   * @input '/admin/core/security-events?preset=new'; '/admin/core/apps'.
   * @output path + { preset: 'new' }; path + null.
   */
  it('splits an admin link', () => {
    expect(linkParts('/admin/core/security-events?preset=new')).toEqual({ path: '/admin/core/security-events', query: { preset: 'new' } });
    expect(linkParts('/admin/core/apps')).toEqual({ path: '/admin/core/apps', query: null });
  });

  /**
   * @description The kind of a log row: errors, refused actions, sign-in, changes, exports, the
   *   rest.
   * @input log_critical, login_failed, update_denied, login_success, logout, PasswordChanged,
   *   create, update, soft_delete, restore, export_csv, something.
   * @output error, warn, warn, auth, auth, auth, create, update, delete, restore, export, other.
   */
  it('classifies log rows', () => {
    const types = ['log_critical', 'login_failed', 'update_denied', 'login_success', 'logout', 'PasswordChanged', 'create', 'update', 'soft_delete', 'restore', 'export_csv', 'something'];
    expect(types.map(activityKind)).toEqual(['error', 'warn', 'warn', 'auth', 'auth', 'auth', 'create', 'update', 'delete', 'restore', 'export', 'other']);
  });
  /**
   * @description The own event types of the applications are coloured by their ending; the
   *   sign-in of a client of the portal is a sign-in.
   * @input reservation_created, template_update, event_updated, reservations_bulk_cancelled,
   *   approval_delete, portal_login, payment.
   * @output create, update, update, delete, delete, auth, other.
   */
  it('classifies the own event types of the applications', () => {
    const types = ['reservation_created', 'template_update', 'event_updated', 'reservations_bulk_cancelled', 'approval_delete', 'portal_login', 'payment'];
    expect(types.map(activityKind)).toEqual(['create', 'update', 'update', 'delete', 'delete', 'auth', 'other']);
  });

  /**
   * @description A money value is an amount of its currency in whole units, anything else a
   *   number in the admin language (a sum keeps one decimal).
   * @input 1284.4 EUR money (cs-CZ); 1284 count; 2.5 count; money without a currency (en-US).
   * @output the Intl texts of those formats.
   */
  it('formats a value by the unit of its metric', () => {
    const money = (locale: string, value: number) => new Intl.NumberFormat(locale, { style: 'currency', currency: 'EUR', maximumFractionDigits: 0 }).format(value);
    expect(formatMetricValue(1284.4, { unit: 'money', currency: 'EUR' }, 'cs-CZ')).toBe(money('cs-CZ', 1284.4));
    expect(formatMetricValue(1284, { unit: 'count', currency: null }, 'cs-CZ')).toBe(new Intl.NumberFormat('cs-CZ').format(1284));
    expect(formatMetricValue(2.5, {}, 'en-US')).toBe('2.5');
    expect(formatMetricValue(7, { unit: 'money', currency: null }, 'en-US')).toBe('7');
  });
});
