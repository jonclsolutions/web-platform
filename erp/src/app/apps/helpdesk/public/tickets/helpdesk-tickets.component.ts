/**
 * @file helpdesk-tickets.component.ts
 * @path src/app/apps/helpdesk/public/tickets/helpdesk-tickets.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reports of the client who is in (his projects and his general questions), the last
 *   changed first, with their state; a click opens one.
 * @dependencies HelpdeskPublicService.
 */

import { ChangeDetectionStrategy, Component, OnInit, inject, input, output, signal } from '@angular/core';
import { HelpdeskPublicService, PublicTicket, formatMoment } from '../helpdesk-public.service';

@Component({
  selector: 'app-helpdesk-tickets-list',
  standalone: true,
  templateUrl: './helpdesk-tickets.component.html',
  styleUrls: ['../helpdesk-theme.css', '../helpdesk-status.css', './helpdesk-tickets.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class HelpdeskTicketsComponent implements OnInit {
  private readonly helpdesk = inject(HelpdeskPublicService);

  /** Texts `tickets`, `report` (names of the kinds) and `errors` of the module. */
  readonly texts = input<Record<string, string> | null>(null);
  readonly errorTexts = input<Record<string, string> | null>(null);
  /** Translation code of the language. */
  readonly lang = input('cz');
  /** A report to open. */
  readonly opened = output<string>();
  /** The entry ended meanwhile. */
  readonly expired = output<void>();

  /** The reports (null = loading). */
  readonly tickets = signal<PublicTicket[] | null>(null);
  readonly failed = signal(false);

  ngOnInit(): void {
    this.load();
  }

  /** @description Loads the reports. */
  load(): void {
    this.failed.set(false);
    this.helpdesk.tickets().subscribe({
      next: tickets => this.tickets.set(tickets ?? []),
      error: err => err?.status === 401 ? this.expired.emit() : this.failed.set(true),
    });
  }

  /**
   * @description Date of the last change.
   * @param ticket Report.
   */
  changed(ticket: PublicTicket): string {
    return formatMoment(ticket.updated_at, this.lang());
  }
}
