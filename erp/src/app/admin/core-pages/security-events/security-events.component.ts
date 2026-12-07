/**
 * @file security-events.component.ts
 * @path src/app/admin/core-pages/security-events/security-events.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Admin page of the security monitoring (core_security_events) in two tabs
 * (2026-11): "Události" - table of suspicious events with triage (state change + note); "Přehled"
 * - volume chart of the last N days and the retention setting (GDPR clean-up) with an immediate
 * manual purge, loaded on its first opening. The tab is in the address (`?tab=overview`), so a
 * reload and Back keep it; a click on a chart day opens the events of that day.
 * @note Evaluation (2026-11): the detail explains the event (what happened, what we recommend)
 * with links to the account and to all events of the IP; the triage offers only the states the
 * API allows (a confirmed attack only goes on to "Útok uzavřen"), can evaluate the other new
 * events of the same type from the IP the same way, and keeps the note within 1000 characters.
 * Only a reviewed event or a false positive has Delete.
 * @note Who tries what (issue #84, patch 2): the detail lists every tried request of the event
 * (method, address with the names of its parameters, what was found, how many times), the metadata
 * of the request and the network of the IP (local DB-IP Lite - attributed with a link); "Vše o této
 * IP / o tomto účtu" opens the actor: guess bot / person, what it tried, its tools and the timeline
 * of its events (a row opens the event). The overview tab starts with "Kdo co zkouší" (24 h / 7
 * days): top actors, addresses, User-Agents, networks and a link to the list preset `probing`.
 * @note Sample of a request (issue #84, patch 3): a sysadmin opens the sample of the first request
 * of an exploring event in its detail ("Zobrazit ukázku požadavku" - loaded only on the click, the
 * API logs every view); shown as plain text. Other accounts only see that there is one.
 * @note Retention: a shorter period deletes records - only an account that may delete them gets
 * the shorter choices; the save first shows how many records go (GET impact) and the API asks for
 * the password (step-up, the interceptor of app.config.ts).
 * @dependencies
 * - BaseDataComponent: Standard CRUD / pagination for `core/security_events`.
 * - ConfirmDialogService: Confirmation BEFORE the destructive purge, a shorter retention and a
 *   'false_positive' triage.
 * - ResourceCacheService: the retention setting is kept 3 min (dropped after a save); the events
 *   and the chart are always loaded fresh.
 * - Config.create* factory functions: i18n-aware definitions.
 * - AdminModalComponent: the frame of the triage popup.
 * - RowButtonBuilderComponent (SHARED_UI_BUILDERS): the page tabs; ActivatedRoute: the tab in the address.
 * - RouterLink: the links of the detail (the account) and of the retention (Legal documents).
 * - admin-date-format: who evaluated an event when, in the admin format of the language.
 */

import { Component, ChangeDetectionStrategy, DestroyRef, ElementRef, OnInit, ViewChild, inject } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { CommonModule, formatDate } from '@angular/common';
import { RouterLink } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { FormsModule } from '@angular/forms';
import * as Core from '../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../components/base-data/base-data.component';
import { ConfirmDialogService } from '../../../core/services/confirm-dialog.service';
import { ResourceCacheService } from '../../../core/services/resource-cache.service';

/** Key of the cached retention setting (ResourceCacheService). */
export const SECURITY_SETTINGS_CACHE_KEY = 'core:security_settings';
import * as Config from './security-events.config';
import { GraphBuilderComponent } from '../../components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../shared/interfaces/graph-format';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { AdminModalComponent } from '../../components/admin-modal/admin-modal.component';
import { RowButton, RowButtonItems } from '../../components/builders/row-button-builder/row-button';
import { adminDateFormat } from '../../shared-date/admin-date-format';

/** Tab of the page: the event table or the overview (chart + retention). */
export type SecurityEventsTab = 'events' | 'overview';

interface SecuritySetting {
  id: number;
  retention_days: number;
}

/** What a shorter retention would delete now (GET core/security_settings/impact). */
interface RetentionImpact {
  deleted_count: number;
  kept_attacks: number;
}

/** Explanation of an event: its label, what happened, what we recommend. */
type EventExplanation = ReturnType<typeof Config.buildEventExplanation>;

/** Role that may do everything (also shorten the retention without the delete permission). */
const SYSADMIN_ROLE_NAME = 'sysadmin';

interface SecurityStatRow {
  day: string;
  severity: 'info' | 'warning' | 'critical';
  total: number;
}

interface ChartDay {
  day: string;
  info: number;
  warning: number;
  critical: number;
  total: number;
}

@Component({
  selector: 'app-core-security-events',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterLink, SHARED_UI_BUILDERS, GraphBuilderComponent, PageHeaderComponent, AdminModalComponent],
  templateUrl: './security-events.component.html',
  styleUrls: ['../../shared-styles/page.css', '../../shared-styles/modal.css', './security-events.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class SecurityEventsComponent extends BaseDataComponent<any> implements OnInit {

  protected override translationSection: string = 'security-events';

  /** List preset of the calendar link ("waiting for you"): `?preset=new` - see BaseDataComponent.linkPresets. */

  protected override readonly linkPresets = ['new', 'probing'];

  public override t(key: string): string {
    return this.i18n.getValue(`security-events.${key}`);
  }

  tableCaption: string = '';

  override apiEndpoint: string = 'core/security_events';

  tableColumns: Core.ColumnDefinition[] = [];

  private confirmDialog = inject(ConfirmDialogService);
  private resourceCache = inject(ResourceCacheService);
  private route = inject(ActivatedRoute);
  private destroyRef = inject(DestroyRef);

  // ── Page tabs ──────────────────────────────────────────────────────────────
  /** Open tab - from the address (`?tab=overview`), the events without it. */
  activeTab: SecurityEventsTab = 'events';
  /** The overview loads its chart and retention only once, on its first opening. */
  private overviewLoaded = false;
  private readonly tabButtons = new RowButtonItems();

  override filters: Core.FilterParams = {
    sort_by: 'last_seen_at',
    sort_direction: 'desc'
  };

  // ── Volume chart of the last N days ──────────────────────────────────────
  statsLoading = true;
  statsDays = 14;
  /** Periods of the chart offered (days). */
  readonly chartRangeOptions = [7, 14, 30];
  chartDays: ChartDay[] = [];
  chartMaxTotal = 1;
  chartSegments: { info: number; warning: number; critical: number }[] = [];

  hoveredChartIndex: number | null = null;
  tooltipHorizontal: 'left' | 'center' | 'right' = 'center';

  private readonly MIN_SEGMENT_SHARE = 0.14;

  /** The chart box - a longer period scrolls on a small screen and opens at today (the right). */
  @ViewChild('chartScroll') private chartScroll?: ElementRef<HTMLElement>;

  // ── Retention settings (core_security_settings) ───────────────────────────
  settingsLoading = true;
  settingsSaving = false;
  retentionDays: number = 90;
  /** The stored period - a lower choice shortens the retention (null = not loaded). */
  savedRetentionDays: number | null = null;

  // ── Manual purge ───────────────────────────────────────────────────────────
  purging = false;

  // ── Triage modal ───────────────────────────────────────────────────────
  triageItem: any | null = null;
  triageStatus: string = 'new';
  triageNotes: string = '';
  triageSaving = false;
  /** States the triage of the open event may set (by its current state). */
  triageStatusOptions: { value: string; label: string }[] = [];
  triageExplanation: EventExplanation | null = null;
  /** Other new events of the same type from the same IP (meta of the API). */
  triageSimilarCount = 0;
  triageApplySimilar = false;
  /** Longest note of an event (the API rule). */
  readonly notesMaxLength = 1000;

  /** Explanation of the event in the detail. */
  detailsExplanation: EventExplanation | null = null;
  /** The event of the open detail as the API sent it (hits, request_meta, network - issue #84). */
  detailsEvent: any | null = null;
  /** The sample of the request of the open detail (sysadmin, loaded on demand - patch 3). */
  payload: Config.SecurityEventPayload | null = null;
  payloadLoading = false;
  payloadError = false;

  // ── Actor (everything one IP / account did, issue #84) ─────────────────────
  /** The open actor (null = closed); `actorLoading` while it loads, `actorError` when it failed. */
  actor: Config.SecurityActor | null = null;
  actorOpen = false;
  actorLoading = false;
  actorError = false;
  /** Heading of the actor window ("IP …" / "Účet …"). */
  actorHeading = '';

  // ── Who tries what (overview tab, issue #84) ───────────────────────────────
  probing: Config.SecurityOverview | null = null;
  probingLoading = false;
  probingError = false;
  probingDays = 7;
  /** Periods of the overview (days). */
  readonly probingDayOptions = [1, 7];
  /** Most distinct requests kept of one event (a hint under a full list). */
  readonly maxEventHits = Config.MAX_EVENT_HITS;


  readonly retentionOptions = [7, 14, 30, 60, 90, 180, 365];

  graphColumns: GraphColumnOption[] = [];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);

    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createButtons(this.i18n);
      this.tableColumns = Config.createTableColumns(this.i18n);
      this.filterColumns = Config.createFilterColumns(this.i18n);
      this.detailsColumns = Config.createDetailsColumns(this.i18n);
      this.formFields = Config.createFormFields(this.i18n);
      if (this.triageItem) {
        // Texts loaded while the triage is open: its states and its explanation in the language.
        this.triageStatusOptions = Config.createStatusOptions(this.i18n, Config.triageStatusValues(this.triageItem.status || 'new'));
        this.triageExplanation = Config.buildEventExplanation(this.triageItem, this.i18n);
      }
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.formFields, this.filterColumns);
      this.cd.markForCheck();
    });
  }

  get toolbarButtons(): Core.Button[] {
    return Config.createToolbarButtons(this.i18n).map(btn => {
      const updatedBtn = { ...btn };

      if (updatedBtn.permission && !this.permissionService.hasPermission(updatedBtn.permission)) {
        updatedBtn.showIf = false;
      }

      if (btn.action === 'toggleFilters') {
        updatedBtn.label = this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters');
        updatedBtn.isActive = this.isFilterVisible;
      }
      return updatedBtn;
    });
  }

  override handleToolbarAction(action: string): void {
    const actions: { [key: string]: () => void } = {
      toggleFilters: () => this.toggleFilters(),
      openGraphBuilder: () => this.openGraphBuilder(),
      exportActiveTable: () => this.exportActiveTable(),
    };
    if (actions[action]) actions[action]();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    this.route.queryParamMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(params =>
      this.applyTab(params.get('tab') === 'overview' ? 'overview' : 'events'));
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  /** @description Page tabs: Události (the table), Přehled (chart + retention). */
  get tabItems(): RowButton[] {
    return this.tabButtons.update([
      { value: 'events', label: this.t('tab_events'), icon: 'list' },
      { value: 'overview', label: this.t('tab_overview'), icon: 'bar-chart' },
    ]);
  }

  /**
   * @description Opens a tab through the address (a new history entry - Back returns to the
   *   previous tab); the events tab has no parameter.
   * @param tab Tab to open.
   */
  switchTab(tab: SecurityEventsTab): void {
    if (tab === this.activeTab) return;
    this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { tab: tab === 'overview' ? 'overview' : null },
      queryParamsHandling: 'merge',
    });
  }

  /**
   * @description Shows a tab; the first opening of the overview loads the chart and the
   *   retention setting (the events tab never needs them).
   * @param tab Tab from the address.
   */
  private applyTab(tab: SecurityEventsTab): void {
    this.activeTab = tab;
    if (tab === 'overview' && !this.overviewLoaded) {
      this.overviewLoaded = true;
      this.loadProbing();
      this.loadStats();
      this.loadSettings();
    }
    this.cd.markForCheck();
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }


  override handleViewDetails(item: any): void {
    this.getItemDetails(item.id).subscribe({
      next: (details) => this.showEventDetails(details),
      complete: () => this.cd.markForCheck(),
    });
  }

  /**
   * @description Shows the detail of a loaded event: readable values (the account, who evaluated
   *   it, the details as lines) and its explanation above them.
   * @param event Event of the API.
   */
  showEventDetails(event: any): void {
    this.selectedItemForDetails = Config.toDetailsView(event, value => this.formatDateTime(value));
    this.detailsExplanation = event ? Config.buildEventExplanation(event, this.i18n) : null;
    if (this.detailsEvent?.id !== event?.id) this.resetPayload();
    this.detailsEvent = event ?? null;
    this.showDetails = !!event;
    this.cd.markForCheck();
  }

  /**
   * @description A date and time in the admin format of the language (who evaluated the event when,
   *   the times of the requests and of the actor).
   * @param value ISO date of the API.
   */
  formatDateTime(value: string): string {
    const date = new Date(value);
    if (isNaN(date.getTime())) return value;
    try {
      return formatDate(date, adminDateFormat(this.i18n, 'datetime'), this.i18n.getDateLocale());
    } catch {
      return date.toLocaleString();
    }
  }

  override handleCloseDetails(): void {
    this.selectedItemForDetails = null;
    this.detailsExplanation = null;
    this.detailsEvent = null;
    this.resetPayload();
    this.showDetails = false;
    this.cd.markForCheck();
  }

  /** @description Whether the user may open the account of an event (the Accounts page). */
  get canOpenAccounts(): boolean {
    return this.isSysadmin || this.hasAnyPermission('core-administrators-view');
  }

  /**
   * @description "Všechny události z této IP": closes the detail and filters the table by the IP.
   * @param ip IP address of the event.
   */
  showEventsFromIp(ip: string): void {
    this.handleCloseDetails();
    // Exactly this IP (a condition of the filter builder - 10.0.0.1 is not 10.0.0.10).
    this.filters = this.filtersWithConditions([{ f: 'ip_address', o: 'eq', v: ip }]);
    this.isFilterVisible = true;
    this.currentPage = 1;
    this.refreshData();
  }

  /** @description The tried requests of the event in the detail (issue #84). */
  get detailsHits(): Config.SecurityEventHit[] {
    return Array.isArray(this.detailsEvent?.hits) ? this.detailsEvent.hits : [];
  }

  /** @description The metadata of the request and the network of the IP in the detail. */
  get detailsMetaLines(): { label: string; value: string }[] {
    return this.detailsEvent ? Config.requestMetaLines(this.detailsEvent, this.i18n) : [];
  }

  /** @description Whether the open detail offers its sample of the request (sysadmin, one exists). */
  get canShowPayload(): boolean {
    return this.isSysadmin && !!this.detailsEvent?.has_payload;
  }

  /**
   * @description Loads the sample of the request of the open event (the API logs the view); a
   *   second click while loading or shown does nothing.
   */
  showPayload(): void {
    const id = this.detailsEvent?.id;
    if (!id || this.payloadLoading || this.payload) return;
    this.payloadLoading = true;
    this.payloadError = false;
    this.cd.markForCheck();
    this.dataHandler.get<Config.SecurityEventPayload>(`${this.apiEndpoint}/${id}/payload`).subscribe({
      next: (res) => {
        if (this.detailsEvent?.id !== id) return;
        this.payload = res?.sample !== undefined ? res : null;
        this.payloadError = !this.payload;
        this.payloadLoading = false;
        this.cd.markForCheck();
      },
      error: () => {
        this.payloadLoading = false;
        this.payloadError = true;
        this.cd.markForCheck();
      },
    });
  }

  /** @description The hint under the sample with its period ("… po 30 dnech …"). */
  get payloadHint(): string {
    return this.t('payload_hint').replace('{days}', String(this.payload?.retention_days ?? 30));
  }

  /** @description Forgets the sample (another event, the detail closed). */
  private resetPayload(): void {
    this.payload = null;
    this.payloadLoading = false;
    this.payloadError = false;
  }

  /** @description The tried address of a request ("/path?names"). */
  hitAddress(hit: Config.SecurityEventHit): string {
    return Config.hitAddress(hit);
  }

  /** @description One line of a network ("Provider (AS…) · CZ · datacentrum / cloud"). */
  networkLabel(network: Config.IpNetworkInfo | null | undefined): string {
    return Config.networkLabel(network, this.i18n);
  }

  /** @description Label of the bot / person guess. */
  kindLabel(kind: Config.ActorKind): string {
    return this.t(`actor_kind_${kind}`);
  }

  /** @description Event types with their label and count, the most frequent first. */
  typeEntries(types: Record<string, number> | null | undefined): { type: string; label: string; count: number }[] {
    return Config.typeEntries(types, this.i18n);
  }

  /** @description Label of one event type. */
  typeLabel(type: string): string {
    return this.t(`event_${type}`);
  }

  /**
   * @description Opens everything one IP or account did (closes the detail first): its network,
   *   the guess, what it tried, its tools and the timeline.
   * @param query `ip` or `user_id`.
   */
  openActor(query: { ip?: string | null; user_id?: number | null }): void {
    const param = query.ip ? `ip=${encodeURIComponent(query.ip)}` : query.user_id ? `user_id=${query.user_id}` : '';
    if (!param) return;
    this.handleCloseDetails();
    this.actor = null;
    this.actorError = false;
    this.actorLoading = true;
    this.actorOpen = true;
    this.actorHeading = query.ip ? this.t('actor_title_ip').replace('{ip}', query.ip) : this.t('actor_title_user');
    this.cd.markForCheck();
    this.dataHandler.get<Config.SecurityActor>(`${this.apiEndpoint}/actor?${param}`).subscribe({
      next: (res) => {
        this.actor = res?.summary && res?.actor ? res : null;
        this.actorError = !this.actor;
        this.actorLoading = false;
        const account = res?.actor?.accounts?.[0];
        if (!query.ip && account) this.actorHeading = this.t('actor_title_user_named').replace('{name}', account.full_name);
        this.cd.markForCheck();
      },
      error: () => {
        this.actorLoading = false;
        this.actorError = true;
        this.cd.markForCheck();
      },
    });
  }

  /** @description Closes the actor window. */
  closeActor(): void {
    this.actorOpen = false;
    this.actor = null;
    this.cd.markForCheck();
  }

  /**
   * @description A row of the timeline: closes the actor and opens the event (its detail).
   * @param id Id of the event.
   */
  openActorEvent(id: number): void {
    this.closeActor();
    this.openRecord({ id });
  }

  /** @description "Filtrovat v Událostech": the list of the events of the actor's IP. */
  showActorInList(): void {
    const ip = this.actor?.actor?.ip;
    if (!ip) return;
    this.closeActor();
    this.showEventsFromIp(ip);
    this.switchTab('events');
  }

  /**
   * @description Changes the period of "Kdo co zkouší" and reloads it.
   * @param days 1 or 7.
   */
  setProbingDays(days: number): void {
    const value = Number(days);
    if (!this.probingDayOptions.includes(value) || value === this.probingDays) return;
    this.probingDays = value;
    this.loadProbing();
  }

  /** @description Loads who explores the server over the chosen period. */
  private loadProbing(): void {
    this.probingLoading = true;
    this.probingError = false;
    this.cd.markForCheck();
    this.dataHandler.get<Config.SecurityOverview>(`${this.apiEndpoint}/overview?days=${this.probingDays}`).subscribe({
      next: (res) => {
        // An answer without the lists is no overview (the card says it could not be loaded).
        this.probing = res && Array.isArray(res.actors) ? res : null;
        this.probingError = !this.probing;
        this.probingLoading = false;
        this.cd.markForCheck();
      },
      error: () => {
        this.probing = null;
        this.probingLoading = false;
        this.probingError = true;
        this.cd.markForCheck();
      },
    });
  }

  /** @description "Zobrazit události průzkumu": the list with the preset `probing` (any time). */
  showProbingEvents(): void {
    this.filters = { sort_by: 'last_seen_at', sort_direction: 'desc', preset: 'probing' };
    this.currentPage = 1;
    this.refreshData();
    this.switchTab('events');
  }

  handleEditTriage(item: any): void {
    this.triageItem = item;
    this.triageStatus = item.status || 'new';
    this.triageNotes = item.notes || '';
    this.triageStatusOptions = Config.createStatusOptions(this.i18n, Config.triageStatusValues(this.triageStatus));
    this.triageExplanation = Config.buildEventExplanation(item, this.i18n);
    this.triageSimilarCount = 0;
    this.triageApplySimilar = false;
    this.loadSimilarCount(item.id);
    this.cd.markForCheck();
  }

  /**
   * @description Loads how many other new events of the same type from the same IP there are
   *   (meta of the detail) - the triage offers to evaluate them the same way.
   * @param id Id of the evaluated event.
   */
  private loadSimilarCount(id: number | undefined): void {
    if (id === undefined || id === null) return;
    this.dataHandler.getWithMeta<any, { similar_new_count?: number }>(`${this.apiEndpoint}/${id}`).subscribe({
      next: (res) => {
        if (this.triageItem?.id !== id) return;
        this.triageSimilarCount = Number(res?.meta?.similar_new_count) || 0;
        this.cd.markForCheck();
      },
      error: () => { /* the triage works without the offer */ },
    });
  }

  /**
   * @description Whether the triage offers to evaluate the similar new events too - not for
   *   "Nová" (nothing to evaluate) and not for the closing of an attack (the API skips it).
   */
  get canApplyToSimilar(): boolean {
    return this.triageSimilarCount > 0 && this.triageStatus !== 'new' && this.triageStatus !== 'attack_closed';
  }

  /** @description The question about the similar events with their count. */
  get triageApplySimilarLabel(): string {
    return this.t('triage_apply_similar').replace('{count}', String(this.triageSimilarCount));
  }

  /** @description Counter of the note ("120 / 1000"). */
  get triageNotesCounter(): string {
    return this.t('triage_notes_counter')
      .replace('{count}', String(this.triageNotes?.length ?? 0))
      .replace('{max}', String(this.notesMaxLength));
  }

  /** @description Hint under the state: a confirmed attack stays as evidence, a closed one keeps its state. */
  get triageStatusHint(): string {
    if (this.triageStatus === 'confirmed_attack') return this.t('triage_attack_hint');
    if (this.triageStatus === 'attack_closed') return this.t('triage_closed_hint');
    return '';
  }

  /** @description Label of the evaluated event type (not its technical key). */
  get triageTypeLabel(): string {
    return this.triageExplanation?.label ?? this.triageItem?.event_type ?? '';
  }

  closeTriageModal(): void {
    if (this.triageSaving) return;
    this.triageItem = null;
    this.cd.markForCheck();
  }

  /**
   * @description Saves the triage decision (state + note). A change to 'false_positive' is
   * confirmed by a dialog as well.
   */
  async saveTriage(): Promise<void> {
    if (!this.triageItem || this.triageSaving) return;

    if (this.triageStatus === 'false_positive') {
      const confirmed = await this.confirmDialog.open(
        this.t('mark_false_positive_confirm_title'),
        this.t('mark_false_positive_confirm_message')
      );
      if (!confirmed) return;
    }

    this.triageSaving = true;
    this.cd.markForCheck();

    const body: Record<string, unknown> = { status: this.triageStatus, notes: this.triageNotes };
    if (this.canApplyToSimilar && this.triageApplySimilar) body['apply_to_similar'] = true;

    this.dataHandler.putWithMeta<any, { applied_to_similar?: number }>(`${this.apiEndpoint}/${this.triageItem.id}`, body).subscribe({
      next: (res) => {
        this.triageSaving = false;
        this.triageItem = null;
        this.afterTriageSaved(res?.data);
        const similar = Number(res?.meta?.applied_to_similar) || 0;
        this.alertDialogService.open(
          this.t('saved_title'),
          similar > 0 ? this.t('triage_applied_similar_message').replace('{count}', String(similar)) : this.t('status_updated_message'),
          'success'
        );
        this.refreshData();
      },
      error: () => {
        this.triageSaving = false;
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description The evaluated event changed: its open detail and record show the new state (and
   *   so the right actions - e.g. Delete for a reviewed event).
   * @param saved Event of the API after the save.
   */
  private afterTriageSaved(saved: any): void {
    if (!saved?.id) return;
    if (this.recordItem?.id === saved.id) this.recordItem = saved;
    if (this.showDetails && this.selectedItemForDetails?.id === saved.id) this.showEventDetails(saved);
  }

  /**
   * @description Changes the period of the chart and reloads it.
   * @param days 7 / 14 / 30.
   */
  setStatsDays(days: number): void {
    const value = Number(days);
    if (!this.chartRangeOptions.includes(value) || value === this.statsDays) return;
    this.statsDays = value;
    this.loadStats();
  }

  /** @description Label of a period of the chart ("14 dní"). */
  chartRangeLabel(days: number): string {
    return this.t('chart_range_days').replace('{days}', String(days));
  }

  /**
   * @description Whether the date under a column is shown - every day up to 14 days, every fifth
   *   (counted from today) for a longer period, so the dates do not overlap.
   * @param index Index of the column.
   */
  showChartLabel(index: number): boolean {
    return this.statsDays <= 14 || (this.chartDays.length - 1 - index) % 5 === 0;
  }

  private loadStats(): void {
    this.statsLoading = true;
    this.cd.markForCheck();

    this.dataHandler.get<SecurityStatRow[]>(
      `core/security_events/stats?days=${this.statsDays}`
    ).subscribe({
      next: (res) => {
        this.chartDays = this.buildChartDays(Array.isArray(res) ? res : []);  // payload = rows (finding #6)
        this.chartMaxTotal = Math.max(1, ...this.chartDays.map(d => d.total));
        this.chartSegments = this.chartDays.map(d => this.computeSegmentHeights(d));
        this.statsLoading = false;
        this.cd.markForCheck();
        // After the columns are drawn: today (the last column) in view when the chart scrolls -
        // its right edge to the right edge of the box (not the end of the scroll area, which the
        // hidden tooltips of the last columns make wider).
        setTimeout(() => {
          const box = this.chartScroll?.nativeElement;
          const last = box?.lastElementChild as HTMLElement | null | undefined;
          if (!box || !last) return;
          // The date under the column is wider than the column itself.
          const label = last.querySelector('.sec-chart-label')?.getBoundingClientRect().right ?? 0;
          const overflow = Math.max(last.getBoundingClientRect().right, label) - box.getBoundingClientRect().right;
          if (overflow > 0) box.scrollLeft += overflow;
        });
      },
      error: () => {
        this.chartDays = [];
        this.chartSegments = [];
        this.statsLoading = false;
        this.cd.markForCheck();
      },
    });
  }

  private buildChartDays(rows: SecurityStatRow[]): ChartDay[] {
    const byDay = new Map<string, ChartDay>();

    // Days of the local calendar (the API groups by the day of the server, in the same zone) -
    // `toISOString()` gave the UTC day, so after midnight the today's column was yesterday.
    for (let i = this.statsDays - 1; i >= 0; i--) {
      const d = new Date();
      d.setDate(d.getDate() - i);
      const key = SecurityEventsComponent.localDayKey(d);
      byDay.set(key, { day: key, info: 0, warning: 0, critical: 0, total: 0 });
    }

    for (const row of rows) {
      const entry = byDay.get(row.day);
      if (!entry) continue;
      const totalNum = Number(row.total) || 0;
      entry[row.severity] = (entry[row.severity] || 0) + totalNum;
      entry.total += totalNum;
    }

    return Array.from(byDay.values());
  }

  /**
   * @description Day `YYYY-MM-DD` of a date in the local calendar.
   * @param date Date.
   */
  static localDayKey(date: Date): string {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
  }

  private static readonly TOOLTIP_ESTIMATED_WIDTH = 190;
  private static readonly TOOLTIP_VIEWPORT_MARGIN = 10;

  onChartColumnEnter(event: MouseEvent, index: number): void {
    const target = event.currentTarget as HTMLElement;
    const rect = target.getBoundingClientRect();

    const viewportWidth = window.innerWidth;
    const centerX = rect.left + rect.width / 2;
    const halfTooltip = SecurityEventsComponent.TOOLTIP_ESTIMATED_WIDTH / 2;
    const margin = SecurityEventsComponent.TOOLTIP_VIEWPORT_MARGIN;

    if (centerX - halfTooltip < margin) {
      this.tooltipHorizontal = 'left';
    } else if (centerX + halfTooltip > viewportWidth - margin) {
      this.tooltipHorizontal = 'right';
    } else {
      this.tooltipHorizontal = 'center';
    }

    this.hoveredChartIndex = index;
    this.cd.markForCheck();
  }

  onChartColumnLeave(): void {
    this.hoveredChartIndex = null;
    this.cd.markForCheck();
  }

  /**
   * @description A click on a chart day: filters the events to that day and opens the events tab.
   * @param day Day 'YYYY-MM-DD'.
   */
  filterByChartDay(day: string): void {
    // The day as a condition of the filter builder (last seen = that day).
    this.filters = this.filtersWithConditions([{ f: 'last_seen_at', o: 'eq', v: day }]);
    this.isFilterVisible = true;
    this.currentPage = 1;
    this.refreshData();
    this.switchTab('events');
    this.cd.markForCheck();
  }

  formatChartDayLabel(day: string): string {
    const d = new Date(day + 'T00:00:00');
    return d.toLocaleDateString(this.i18n.getDateLocale(), { day: 'numeric', month: 'numeric' });
  }

  formatChartDayLabelFull(day: string): string {
    const d = new Date(day + 'T00:00:00');
    return d.toLocaleDateString(this.i18n.getDateLocale(), { day: 'numeric', month: 'long', year: 'numeric' });
  }

  private computeSegmentHeights(day: ChartDay): { info: number; warning: number; critical: number } {
    const total = day.total;
    if (total <= 0 || this.chartMaxTotal <= 0) {
      return { info: 0, warning: 0, critical: 0 };
    }

    const barHeightPercent = (total / this.chartMaxTotal) * 100;
    const counts: Record<'info' | 'warning' | 'critical', number> = {
      info: day.info,
      warning: day.warning,
      critical: day.critical,
    };
    const keys: Array<'info' | 'warning' | 'critical'> = ['info', 'warning', 'critical'];

    const shares: Record<string, number> = {};
    keys.forEach(k => { shares[k] = counts[k] / total; });

    const forced = keys.filter(k => counts[k] > 0 && shares[k] < this.MIN_SEGMENT_SHARE);
    const free = keys.filter(k => !forced.includes(k));
    const forcedTotal = forced.length * this.MIN_SEGMENT_SHARE;

    if (forcedTotal < 1) {
      const freeCountSum = free.reduce((sum, k) => sum + counts[k], 0);
      const remaining = 1 - forcedTotal;
      forced.forEach(k => { shares[k] = this.MIN_SEGMENT_SHARE; });
      free.forEach(k => {
        shares[k] = freeCountSum > 0 ? (counts[k] / freeCountSum) * remaining : 0;
      });
    }

    return {
      info: shares['info'] * barHeightPercent,
      warning: shares['warning'] * barHeightPercent,
      critical: shares['critical'] * barHeightPercent,
    };
  }

  private loadSettings(): void {
    this.settingsLoading = true;
    this.cd.markForCheck();

    this.resourceCache.get(SECURITY_SETTINGS_CACHE_KEY, () => this.dataHandler.get<SecuritySetting>('core/security_settings')).subscribe({
      next: (res) => {
        this.retentionDays = res?.retention_days ?? 90;
        this.savedRetentionDays = res?.retention_days ?? null;
        this.settingsLoading = false;
        this.cd.markForCheck();
      },
      error: () => {
        this.settingsLoading = false;
        this.cd.markForCheck();
      },
    });
  }

  /** @description Whether the signed-in account is a sysadmin (UX only - the API decides). */
  get isSysadmin(): boolean {
    return this.authService.getUserRole() === SYSADMIN_ROLE_NAME;
  }

  /** @description Whether the account may shorten the retention (it deletes records). */
  get canShortenRetention(): boolean {
    return this.isSysadmin || this.hasAnyPermission('core-security-delete');
  }

  /**
   * @description Periods offered: all of them to an account that may delete records, otherwise
   *   only the stored one and longer (a shorter one would delete records).
   */
  get retentionChoices(): number[] {
    const saved = this.savedRetentionDays;
    const options = saved !== null && !this.retentionOptions.includes(saved)
      ? [...this.retentionOptions, saved].sort((a, b) => a - b)
      : [...this.retentionOptions];
    return this.canShortenRetention || saved === null ? options : options.filter(days => days >= saved);
  }

  /**
   * @description Saves the retention period. A shorter period first shows how many records the
   *   nightly clean-up will delete (the confirmed attacks stay) and goes on only after the
   *   confirmation; the API then asks for the password (step-up).
   */
  async saveRetention(): Promise<void> {
    if (this.settingsSaving) return;
    const days = Number(this.retentionDays);
    if (this.savedRetentionDays !== null && days < this.savedRetentionDays) {
      if (!this.canShortenRetention) return;
      const confirmed = await this.confirmShorterRetention(days);
      if (!confirmed) return;
    }
    this.settingsSaving = true;
    this.cd.markForCheck();

    this.dataHandler.put<SecuritySetting>('core/security_settings', {
      retention_days: days,
    } as any).subscribe({
      next: (res) => {
        this.resourceCache.invalidate(SECURITY_SETTINGS_CACHE_KEY);
        this.retentionDays = res?.retention_days ?? days;
        this.savedRetentionDays = this.retentionDays;
        this.settingsSaving = false;
        this.alertDialogService.open(this.t('saved_title'), this.t('retention_updated_message'), 'success');
        this.cd.markForCheck();
      },
      error: () => {
        this.settingsSaving = false;
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Asks before a shorter retention with the number of the records it deletes.
   * @param days The new period.
   * @returns Whether to save; false also when the count could not be loaded.
   */
  private async confirmShorterRetention(days: number): Promise<boolean> {
    let impact: RetentionImpact | null = null;
    try {
      impact = await firstValueFrom(this.dataHandler.get<RetentionImpact>(`core/security_settings/impact?retention_days=${days}`));
    } catch {
      return false;
    }
    return this.confirmDialog.open(
      this.t('retention_impact_title'),
      this.t('retention_impact_message')
        .replace('{count}', String(impact?.deleted_count ?? 0))
        .replace('{days}', String(days))
        .replace('{attacks}', String(impact?.kept_attacks ?? 0)),
      { confirm: this.t('retention_impact_confirm') }
    );
  }

  /** @description Whether the user may open the retention of the other personal data (Legal documents). */
  get canViewLegalRetention(): boolean {
    return this.isSysadmin || this.hasAnyPermission('core-legal-config-view');
  }

  /**
   * @description Immediate manual purge of the records older than the retention period - a
   * destructive bulk action, always confirmed by a dialog first.
   */
  async purgeOldEvents(): Promise<void> {
    if (this.purging) return;

    const confirmed = await this.confirmDialog.open(
      this.t('purge_confirm_title'),
      this.t('purge_confirm_message').replace('{days}', String(this.retentionDays))
    );
    if (!confirmed) return;

    this.purging = true;
    this.cd.markForCheck();

    this.dataHandler.delete<{ deleted: number } | null>('core/security_events/purge').subscribe({
      next: (res) => {
        this.purging = false;
        // Translated text with the count of the payload (finding #6) - not the English API message.
        this.alertDialogService.open(
          this.t('purge_done_title'),
          typeof res?.deleted === 'number'
            ? this.t('purge_done_count_message').replace('{count}', String(res.deleted))
            : this.t('purge_done_default_message'),
          'success'
        );
        this.refreshData();
        this.loadStats();
      },
      error: () => {
        this.purging = false;
        this.cd.markForCheck();
      },
    });
  }

  override handleEditFormOpened(item: any): void {
    this.handleEditTriage(item);
  }

  /**
   * Clickable rows: the popup of an event is always its detail (analysts read it first); the
   * triage (edit) stays an action of the record next to Delete.
   */
  protected override recordPopupActions: readonly string[] = ['details'];

  /** @description A row always opens the detail of the event (triage is its action) - already loaded. */
  protected override openRecordView(record: any): void {
    this.showEventDetails(record);
  }

  /** @description The event stays open while its detail or its triage is shown. */
  protected override isRecordViewOpen(): boolean {
    return this.showDetails || !!this.triageItem;
  }

  /** @description Closes the triage and the detail of the event (Back, a deleted event). */
  protected override closeRecordView(): void {
    if (this.triageItem) this.closeTriageModal();
    if (this.showDetails) this.handleCloseDetails();
  }

  override handleItemDeleted(): void {
    this.refreshData();
    this.loadStats();
  }

}
