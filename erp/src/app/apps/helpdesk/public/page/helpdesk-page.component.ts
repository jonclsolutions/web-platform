/**
 * @file helpdesk-page.component.ts
 * @path src/app/apps/helpdesk/public/page/helpdesk-page.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public page /helpdesk: opens the link of an e-mail - to enter, or of one report (`#<token>`, removed from the
 *   address at once), else asks who is in; without an entry the entry form, with one the report
 *   and, for a contact, his reports; after sending the number. An entry that ended while writing goes back to the entry - the written
 *   text stays.
 * @dependencies HelpdeskPublicService, HelpdeskEntryComponent, HelpdeskReportComponent,
 *   HelpdeskTicketsComponent, HelpdeskTicketComponent.
 */

import { ChangeDetectionStrategy, Component, HostListener, inject } from '@angular/core';
import { DOCUMENT, NgTemplateOutlet } from '@angular/common';
import { ActivatedRoute, Router } from '@angular/router';
import { takeUntil } from 'rxjs';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { HelpdeskEntryComponent } from '../entry/helpdesk-entry.component';
import { HelpdeskReportComponent } from '../report/helpdesk-report.component';
import { HelpdeskTicketComponent } from '../ticket/helpdesk-ticket.component';
import { HelpdeskTicketsComponent } from '../tickets/helpdesk-tickets.component';
import { HelpdeskEntry, HelpdeskPublicService, ReportDraft, emptyDraft, helpdeskErrorKey } from '../helpdesk-public.service';

/** States of the page. */
export type HelpdeskPageState = 'loading' | 'entry' | 'report' | 'sent' | 'list' | 'ticket' | 'error';

@Component({
  selector: 'app-helpdesk-page',
  standalone: true,
  imports: [NgTemplateOutlet, HelpdeskEntryComponent, HelpdeskReportComponent, HelpdeskTicketsComponent, HelpdeskTicketComponent],
  templateUrl: './helpdesk-page.component.html',
  styleUrls: ['../helpdesk-theme.css', './helpdesk-page.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class HelpdeskPageComponent extends BasePublicComponent {
  protected readonly translationKey = 'page';
  protected override readonly loadSiteSettings = true;
  private readonly helpdesk = inject(HelpdeskPublicService);
  private readonly document = inject(DOCUMENT);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);

  state: HelpdeskPageState = 'loading';
  entry: HelpdeskEntry | null = null;
  draft: ReportDraft = emptyDraft();
  /** Written answer in the shown report. */
  answer = '';
  /** Number of the sent / shown report. */
  number = '';
  /** Key of the message above the entry (`errors`): a used link, an ended entry. */
  notice: string | null = null;
  /** All texts of the module (the parts take their sections). */
  texts: any = null;

  /** @description Keeps the texts of the parts. */
  protected override onTranslationsLoaded(translations: any): void {
    this.texts = translations;
  }

  /** @description Opens the link of the address, or asks for the current entry. */
  protected override onInit(): void {
    this.start();
  }

  /** @description A link opened in a tab that already shows the page. */
  @HostListener('window:hashchange')
  onHash(): void {
    if (this.document.location.hash.length < 2) return;
    this.start();
    // the router takes the address with the token over in the meantime - put the clean one after it
    setTimeout(() => void this.router.navigate([], { relativeTo: this.route, replaceUrl: true }));
  }

  /** @description Loads the state of the page (also "Zkusit znovu"). */
  start(): void {
    const token = this.takeToken();
    this.state = 'loading';
    this.notice = null;
    (token ? this.helpdesk.openLink(token) : this.helpdesk.session()).pipe(takeUntil(this.destroy$)).subscribe({
      next: entry => entry ? this.enter(entry) : this.show('entry'),
      error: err => {
        const key = helpdeskErrorKey(err);
        if (key === 'link' || key === 'check_fields') {
          this.notice = 'link';
          this.show('entry');
        } else {
          this.show('error');
        }
      },
    });
  }

  /**
   * @description Someone is in: the form with his name and project.
   * @param entry Who is in.
   */
  enter(entry: HelpdeskEntry): void {
    this.entry = entry;
    this.notice = null;
    // a single project is clear; of more the visitor chooses (never a wrong one by itself)
    const only = entry.projects.length === 1 ? entry.projects[0].id : null;
    const known = entry.projects.some(project => project.id === this.draft.project) || (this.draft.project === '' && entry.has_general);
    this.draft = { ...this.draft, name: this.draft.name || entry.name, place: this.draft.place || entry.place, version: this.draft.version || entry.version, project: known ? this.draft.project : only };
    if (entry.ticket) this.openTicket(entry.ticket); else this.show('report');
  }

  /**
   * @description The report was sent.
   * @param number Its number.
   */
  onSent(number: string): void {
    this.number = number;
    this.draft = { ...emptyDraft(), name: this.draft.name, project: this.draft.project, version: this.entry?.version ?? '' };
    this.show('sent');
  }

  /** @description The entry ended while writing - enter again, the text stays. */
  onExpired(): void {
    this.entry = null;
    this.notice = 'expired';
    this.show('entry');
  }

  /** @description Ends the entry (another code or address). */
  leave(): void {
    this.helpdesk.leave().pipe(takeUntil(this.destroy$)).subscribe({ next: () => this.left(), error: () => this.left() });
  }

  /** @description The form of a new report. */
  again(): void {
    this.answer = '';
    this.show('report');
  }

  /** @description The reports of the client. */
  showList(): void {
    this.answer = '';
    this.show('list');
  }

  /**
   * @description Shows a report.
   * @param number Its number.
   */
  openTicket(number: string): void {
    this.number = number;
    this.answer = '';
    this.show('ticket');
  }

  /**
   * @description Leaving the page with a written text asks first.
   * @param event The event of the window.
   */
  @HostListener('window:beforeunload', ['$event'])
  onLeave(event: BeforeUnloadEvent): void {
    if ((this.state === 'ticket' ? this.answer : this.state === 'sent' ? '' : this.draft.description).trim()) event.preventDefault();
  }

  /** @description Translation code of the language of the page. */
  get lang(): string {
    return this.localizationService.getCurrentLanguage();
  }

  /** @description Without an entry. */
  private left(): void {
    this.entry = null;
    this.draft = emptyDraft();
    this.answer = '';
    this.show('entry');
  }

  /**
   * @description Shows a state; the heading gets the focus (screen readers), the page starts at the top.
   * @param state State.
   */
  private show(state: HelpdeskPageState): void {
    const changed = this.state !== 'loading' && this.state !== state;
    this.state = state;
    this.cdr.markForCheck();
    if (changed) setTimeout(() => {
      this.document.defaultView?.scrollTo?.({ top: 0 });
      (this.document.querySelector('.hd-heading') as HTMLElement | null)?.focus?.({ preventScroll: true });
    });
  }

  /** @description Token of the address (`#<64 hex>` / `#<number>.<64 hex>`), removed from it (history, copying). */
  private takeToken(): string | null {
    const { hash, pathname, search } = this.document.location;
    if (hash.length < 2) return null;
    this.document.defaultView?.history.replaceState(this.document.defaultView.history.state, '', pathname + search);
    return hash.slice(1, 101);
  }
}
