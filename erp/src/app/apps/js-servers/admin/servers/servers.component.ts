/**
 * @file servers.component.ts
 * @path src/app/apps/js-servers/admin/servers/servers.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page "Servery" of JS Servery (/admin/js-servers/servers, sysadmin only): every
 *   registered server of the clients in one list, problems first - its state (chyba, neozval se,
 *   varování, zatím nehlásí, v pořádku, zablokován), name, domain, the age of its last report and
 *   its version; the counts of the states above the list and the filter "Jen problémy"; "Přidat
 *   server" opens the window of the form and then shows the key of the new server once. A row opens
 *   the detail of the server.
 * @note The page refreshes itself every minute while the browser tab is visible (quietly - a
 *   failed refresh keeps the list); the ages follow the clock.
 * @dependencies DataHandler (`js-servers/servers`), AdminLocalizationService (section `js-servers`),
 *   PageHeaderComponent, AdminIconComponent, ServerFormComponent, ServerCredentialsComponent,
 *   js-servers.models, admin/shared-styles/status.css.
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { filter, timer } from 'rxjs';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { AdminIconComponent } from '../../../../admin/components/admin-icon/admin-icon.component';
import { ServerFormComponent } from '../server-form/server-form.component';
import { ServerCredentialsComponent } from '../server-credentials/server-credentials.component';
import {
  JsServer, PROBLEM_STATES, STATE_ORDER, ServerState, ServerWithCredentials, ageText, minutesSince, sortServers, stateCounts,
} from '../js-servers.models';

@Component({
  selector: 'app-js-servers',
  standalone: true,
  imports: [RouterLink, PageHeaderComponent, AdminIconComponent, ServerFormComponent, ServerCredentialsComponent],
  templateUrl: './servers.component.html',
  styleUrls: ['../../../../admin/shared-styles/welcome-links.css', '../../../../admin/shared-styles/status.css', '../js-servers-states.css', './servers.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServersComponent implements OnInit {
  /** Interval of the quiet refresh (ms). */
  static readonly POLL_INTERVAL_MS = 60_000;

  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly destroyRef = inject(DestroyRef);

  /** The servers (null until the first answer). */
  readonly servers = signal<JsServer[] | null>(null);
  readonly loadFailed = signal(false);
  /** Only the servers with a problem are listed. */
  readonly problemsOnly = signal(false);
  /** The window of adding a server is open. */
  readonly adding = signal(false);
  /** The key of a new server, shown once (null = no window). */
  readonly created = signal<ServerWithCredentials | null>(null);
  /** Current time (ms) - the ages of the reports; moves every minute, also when a refresh fails. */
  readonly now = signal(Date.now());
  /** When the shown list was loaded (ms, null before the first answer). */
  readonly loadedAt = signal<number | null>(null);
  /** The last refresh failed - the shown list is old (a notice says how old). */
  readonly refreshFailed = signal(false);

  /** The servers problems first. */
  readonly sorted = computed(() => sortServers(this.servers() ?? []));
  /** Counts of the states. */
  readonly counts = computed(() => stateCounts(this.servers() ?? []));
  /** Servers with a problem. */
  readonly problems = computed(() => this.sorted().filter(server => PROBLEM_STATES.includes(server.state)).length);
  /** The listed servers. */
  readonly listed = computed(() => this.problemsOnly() ? this.sorted().filter(server => PROBLEM_STATES.includes(server.state)) : this.sorted());
  /** States with at least one server, in their order. */
  readonly usedStates = computed(() => STATE_ORDER.filter(state => this.counts()[state] > 0));

  /**
   * @description Loads the list, refreshes it every minute while the tab is visible; the clock of
   *   the ages moves every minute even when a refresh fails.
   */
  ngOnInit(): void {
    this.load();
    timer(ServersComponent.POLL_INTERVAL_MS, ServersComponent.POLL_INTERVAL_MS)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => {
        this.now.set(Date.now());
        if (!document.hidden) this.load(true);
      });
  }

  /** @description The notice of an old list: "Could not refresh - the state is from 3 min ago." */
  staleText(): string {
    const loaded = this.loadedAt();
    const minutes = loaded === null ? 0 : Math.max(0, Math.floor((this.now() - loaded) / 60_000));
    return this.fill('stale_data', { age: this.age(minutes) });
  }

  /**
   * @description Loads the servers.
   * @param quiet Refresh: a failure keeps the shown list.
   */
  load(quiet = false): void {
    if (!quiet) this.loadFailed.set(false);
    this.dataHandler.getQuietly<JsServer[]>('js-servers/servers')
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: servers => {
          this.now.set(Date.now());
          this.loadedAt.set(Date.now());
          this.servers.set(servers ?? []);
          this.loadFailed.set(false);
          this.refreshFailed.set(false);
        },
        error: () => {
          if (!quiet || this.servers() === null) this.loadFailed.set(true);
          else this.refreshFailed.set(true);
        },
      });
  }

  /**
   * @description A server was added: closes the form, shows its key once, adds it to the list.
   * @param result The server with its key.
   */
  onAdded(result: ServerWithCredentials | JsServer): void {
    this.adding.set(false);
    if ('credentials' in result) {
      this.created.set(result);
      this.servers.update(servers => [...(servers ?? []), result.server]);
    }
  }

  // ── texts ───────────────────────────────────────────────────────────────────

  /** @description Texts of the section `js-servers`. */
  get strings(): any {
    return this.i18n.getMergedSection('js-servers');
  }

  /**
   * @description Name of a state.
   * @param state State.
   */
  stateLabel(state: ServerState): string {
    return this.text(`state_${state}`) ?? state;
  }

  /**
   * @description The line of a server under its name: the age of the last report, its version and
   *   its problems ("před 3 min · 2026.12.1 · Chyby: 1").
   * @param server Server.
   */
  meta(server: JsServer): string {
    const minutes = minutesSince(server.last_report_at, this.now());
    const parts = [
      minutes === null ? this.text('no_report_yet') ?? '' : this.age(minutes),
      server.last_version ?? '',
      server.last_failed ? this.fill('counts_failed', { failed: server.last_failed }) : '',
      server.last_warnings ? this.fill('counts_warnings', { warnings: server.last_warnings }) : '',
    ];
    return parts.filter(Boolean).join(' · ');
  }

  /**
   * @description "právě teď" / "před 3 min" / "před 2 h" / "před 1 d".
   * @param minutes Whole minutes.
   */
  age(minutes: number): string {
    const age = ageText(minutes);
    return this.fill(age.key, age.values);
  }

  /**
   * @description A text with its placeholders filled.
   * @param key Key inside `js-servers`.
   * @param values Values of the placeholders.
   */
  fill(key: string, values: Record<string, string | number>): string {
    return Object.entries(values).reduce((text, [name, value]) => text.split(`{${name}}`).join(String(value)), this.text(key) ?? '');
  }

  /**
   * @description One text of the section, null when it has none.
   * @param key Key inside `js-servers`.
   */
  text(key: string): string | null {
    const value = this.i18n.getValue(`js-servers.${key}`);
    return value && value !== 'Cannot load text' ? value : null;
  }
}
