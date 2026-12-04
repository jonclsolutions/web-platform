/**
 * @file security-events.config.spec.ts
 * @path src/app/admin/core-pages/security-events/security-events.config.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the configuration of the security monitoring: the event types (the
 *   core ones with their texts in both languages, those of the applications from their manifests),
 *   the states the triage may set, the deletable events, the readable detail and the filters.
 * @dependencies
 * - security-events.config, apps.registry (APPS)
 * - assets/i18n/admin/{cz,en} (the texts of the core types)
 */

import * as Config from './security-events.config';
import { APPS } from '../../../apps/apps.registry';
import adminCz from '../../../../assets/i18n/admin/cz/cz.json';
import adminEn from '../../../../assets/i18n/admin/en/en.json';

describe('security-events.config', () => {
  /** i18n double: the key is the text. */
  const i18n: any = { getValue: (key: string) => key };

  /**
   * @description Every event type of the core has its label, "what happened" and "we recommend"
   *   in Czech and in English (17 types had none before 2026-11 and showed their technical key).
   * @input CORE_EVENT_TYPE_VALUES (with the 4 probing types of issue #84 and the refused realtime
   *   channel of backlog B-02); the `security-events` sections of cz.json and en.json.
   * @output 37 types; no type without event_<type>, explain_<type>_what or
   *   explain_<type>_recommendation.
   */
  it('has the texts of every core event type in both languages', () => {
    expect(Config.CORE_EVENT_TYPE_VALUES.length).toBe(37);
    for (const [lang, file] of [['cz', adminCz], ['en', adminEn]] as const) {
      const section = (file as any)['security-events'];
      const missing = Config.CORE_EVENT_TYPE_VALUES.flatMap(type =>
        [`event_${type}`, `explain_${type}_what`, `explain_${type}_recommendation`].filter(key => !section[key]));
      expect(missing).withContext(lang).toEqual([]);
      expect(section['status_attack_closed']).withContext(lang).toBeTruthy();
    }
  });

  /**
   * @description The page lists the core types first, then the types of every installed
   *   application from its manifest, each once.
   * @input eventTypeValues(); APPS.
   * @output Starts with the core types; contains every `securityEventTypes` entry; no duplicates.
   */
  it('lists the event types of the core and of the applications', () => {
    const types = Config.eventTypeValues();
    expect(types.slice(0, Config.CORE_EVENT_TYPE_VALUES.length)).toEqual([...Config.CORE_EVENT_TYPE_VALUES]);
    for (const app of APPS) {
      for (const type of app.securityEventTypes ?? []) expect(types).withContext(app.id).toContain(type);
    }
    expect(new Set(types).size).toBe(types.length);
    const filter = Config.createFilterColumns(i18n).find(c => c.key === 'event_type')!;
    expect((filter.options as any[]).map(o => o.value)).toEqual(types);
    expect((filter.options as any[])[0].label).toBe('security-events.event_login_captcha_failed');
  });

  /**
   * @description The triage offers only what the API allows: a confirmed attack stays or is
   *   closed, a closed attack keeps its state, "Útok uzavřen" only from a confirmed attack.
   * @input triageStatusValues of new, reviewed, confirmed_attack, attack_closed.
   * @output The four triage states; the same; confirmed_attack + attack_closed; attack_closed.
   */
  it('offers the states the triage may set', () => {
    const triage = ['new', 'reviewed', 'false_positive', 'confirmed_attack'];
    expect(Config.triageStatusValues('new')).toEqual(triage);
    expect(Config.triageStatusValues('reviewed')).toEqual(triage);
    expect(Config.triageStatusValues('confirmed_attack')).toEqual(['confirmed_attack', 'attack_closed']);
    expect(Config.triageStatusValues('attack_closed')).toEqual(['attack_closed']);
    expect(Config.STATUS_TONES['attack_closed']).toBe('info');
    expect(Config.createStatusOptions(i18n, ['attack_closed'])).toEqual([{ value: 'attack_closed', label: 'security-events.status_attack_closed' }]);
  });

  /**
   * @description Delete is offered only for a reviewed event or a false positive - `deletable` of
   *   the API when it is there, the state otherwise.
   * @input isDeletable / the visibleWhen of the delete button for several events.
   * @output true for reviewed / false_positive / deletable true; false for new, attacks and deletable false.
   */
  it('deletes only evaluated events', () => {
    expect(['reviewed', 'false_positive'].map(status => Config.isDeletable({ status }))).toEqual([true, true]);
    expect(['new', 'confirmed_attack', 'attack_closed'].map(status => Config.isDeletable({ status }))).toEqual([false, false, false]);
    expect(Config.isDeletable({ status: 'new', deletable: true })).toBeTrue();
    expect(Config.isDeletable({ status: 'reviewed', deletable: false })).toBeFalse();
    const remove = Config.createButtons(i18n).find(b => b.action === 'delete')!;
    expect(remove.visibleWhen!({ status: 'reviewed' })).toBeTrue();
    expect(remove.visibleWhen!({ status: 'confirmed_attack' })).toBeFalse();
  });

  /**
   * @description The detail shows the account as "name (e-mail)" (the id of a deleted one), who
   *   evaluated the event and when, and the details as lines (a nested value as JSON, empty ones
   *   left out); readable labels, no technical "Route" / "Kontext (JSON)" columns.
   * @input toDetailsView of an event with an account and a reviewer; of an event with a deleted
   *   account and nothing evaluated; contextLines of an object, null and a string.
   * @output user_label / reviewed_label / context_text; '#7', null, null; lines, null, the string;
   *   detail columns user_label, reviewed_label, context_text (lines), no user_id / context_data.
   */
  it('prepares a readable detail', () => {
    const view = Config.toDetailsView({
      id: 1, user_id: 5, user: { full_name: 'Eva', user_email: 'eva@x.cz' },
      reviewed_by: { full_name: 'Jan' }, reviewed_at: '2026-11-29T10:00:00Z',
      context_data: { email: 'eva@x.cz', nested: { a: 1 }, empty: '', none: null },
    }, () => '29. 11. 2026 11:00');
    expect([view.user_label, view.reviewed_label]).toEqual(['Eva (eva@x.cz)', 'Jan · 29. 11. 2026 11:00']);
    expect(view.context_text).toBe('email: eva@x.cz\nnested: {"a":1}');

    const orphan = Config.toDetailsView({ id: 2, user_id: 7, user: null, context_data: {} }, () => '');
    expect([orphan.user_label, orphan.reviewed_label, orphan.context_text]).toEqual(['#7', null, null]);
    expect(Config.contextLines(null)).toBeNull();
    expect(Config.contextLines('raw')).toBe('raw');
    expect(Config.toDetailsView(null, () => '')).toBeNull();

    const columns = Config.createDetailsColumns(i18n);
    const keys = columns.map(c => c.key);
    expect(keys).toContain('user_label');
    expect(keys).toContain('reviewed_label');
    expect(keys).not.toContain('user_id');
    expect(keys).not.toContain('context_data');
    expect(columns.find(c => c.key === 'context_text')!.type).toBe('lines');
    expect(columns.find(c => c.key === 'notes')!.type).toBe('lines');
  });

  /**
   * @description The day of the last occurrence is one date field of the filter builder (= > ≥ < ≤,
   *   a chart day sets "="), also the default sorting; the ID is a number.
   * @input createFilterColumns.
   * @output last_seen_at the only date field, sortable; id of type number.
   */
  it('filters by the day and sorts by the last occurrence', () => {
    const columns = Config.createFilterColumns(i18n);
    expect(columns.filter(c => c.type === 'date').map(c => c.key)).toEqual(['last_seen_at']);
    expect(columns.find(c => c.key === 'last_seen_at')).toEqual(jasmine.objectContaining({ type: 'date', canSort: true }));
    expect(columns.find(c => c.key === 'id')!.type).toBe('number');
  });
  /**
   * @description Helpers of "who tries what" (issue #84): the line of a network, the tried
   *   address, the metadata lines and the types of an actor.
   * @input networks with / without an ASN, hosting, null; hits with / without a leading slash and
   *   parameters; an event without metadata and network, null; types {a: 1, b: 3, c: '2'}, null.
   * @output 'Org (AS1) · CZ · …network_hosting', 'Org · DE', '', 'X'; '/a?x,y', '/b'; [] twice;
   *   b (3), c (2), a (1) with their labels; [].
   */
  it('builds the lines of who tries what', () => {
    expect(Config.networkLabel({ asn: 1, org: 'Org', country: 'CZ', hosting: true }, i18n)).toBe('Org (AS1) · CZ · security-events.network_hosting');
    expect(Config.networkLabel({ asn: null, org: 'Org', country: 'DE', hosting: false }, i18n)).toBe('Org · DE');
    expect(Config.networkLabel(null, i18n)).toBe('');
    expect(Config.networkLabel({ asn: null, org: null, country: 'X', hosting: false }, i18n)).toBe('X');
    expect(Config.hitAddress({ path: '//a', query_keys: 'x,y' })).toBe('/a?x,y');
    expect(Config.hitAddress({ path: 'b', query_keys: null })).toBe('/b');
    expect(Config.requestMetaLines({ id: 1 }, i18n)).toEqual([]);
    expect(Config.requestMetaLines(null, i18n)).toEqual([]);
    expect(Config.typeEntries({ a: 1, b: 3, c: '2' as any }, i18n)).toEqual([
      { type: 'b', label: 'security-events.event_b', count: 3 },
      { type: 'c', label: 'security-events.event_c', count: 2 },
      { type: 'a', label: 'security-events.event_a', count: 1 },
    ]);
    expect(Config.typeEntries(null, i18n)).toEqual([]);
    expect(Config.typeEntries({ z: 'x' as any }, i18n)[0].count).toBe(0);
  });
});
