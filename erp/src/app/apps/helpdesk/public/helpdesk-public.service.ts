/**
 * @file helpdesk-public.service.ts
 * @path src/app/apps/helpdesk/public/helpdesk-public.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API of the public page of the Helpdesk (helpdesk/public/…) and its shapes. The
 *   session is an HttpOnly cookie - the page never sees it; the requests go without the session of
 *   the administration.
 * @dependencies PublicDataService, SKIP_ADMIN_AUTH_CONTEXT, LocalizationService.
 */

import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, map, of, shareReplay, throwError } from 'rxjs';
import { environment } from '../../../../environments/environment';
import { PublicDataService } from '../../../shared/services/public-data.service';
import { LocalizationService } from '../../../shared/services/localization.service';
import type { MultiFileUploadTexts } from '../../../shared/components/multi-file-upload/multi-file-upload.component';
import { SKIP_ADMIN_AUTH_CONTEXT } from '../../../core/interceptors/skip-admin-auth';

/** Kinds of a report (HelpdeskTicket::TYPES) and the ones that ask for the impact. */
export const TICKET_TYPES = ['bug', 'question', 'mismatch', 'idea'] as const;
export type TicketType = typeof TICKET_TYPES[number];
export const TYPES_WITH_IMPACT: readonly TicketType[] = ['bug', 'mismatch'];
export const IMPACTS = ['blocked', 'limited', 'minor'] as const;
export type TicketImpact = typeof IMPACTS[number];

/** Limits of a report (SubmitTicketRequest of the API). */
export const DESCRIPTION_MIN = 10;
export const DESCRIPTION_MAX = 5000;

/** Who is in and what he may report about. */
export interface HelpdeskEntry {
  /** A contact of the client or an account of his administration; false = the support code only. */
  is_verified: boolean;
  /** May send a new report (not with the link of one report). */
  can_report: boolean;
  /** May send a general question without a project (a contact). */
  has_general: boolean;
  /** Page and version the button of an administration sent ('' otherwise). */
  place: string;
  version: string;
  /** Number of the report to show first (its link was opened). */
  ticket: string | null;
  email: string;
  name: string;
  projects: { id: string; name: string; type: string }[];
}

/** State of a report (HelpdeskTicket::STATUSES). */
export type TicketStatus = 'new' | 'in_progress' | 'waiting' | 'resolved';

/** An attachment with its short-lived links. */
export interface PublicAttachment {
  id: number;
  original_filename: string;
  download_url: string | null;
  view_url: string | null;
}

/** A report of the client (PublicTicketResource) - the detail has the optional values too. */
export interface PublicTicket {
  number: string;
  project_name: string | null;
  type: TicketType;
  impact: TicketImpact | null;
  status: TicketStatus;
  summary: string;
  reporter_name: string;
  created_at: string;
  updated_at: string;
  /** false = the project is closed. */
  can_answer?: boolean;
  description?: string;
  place?: string | null;
  happened?: string | null;
  version?: string | null;
  attachments?: PublicAttachment[];
  messages?: { author: 'client' | 'team'; author_name: string; body: string; attachments: PublicAttachment[]; created_at: string }[];
}

/** Values of the form - kept while the page is open (also over a new entry). */
export interface ReportDraft {
  /** Project; '' = a general question, null = not chosen yet. */
  project: string | null;
  type: TicketType | null;
  impact: TicketImpact | null;
  description: string;
  name: string;
  place: string;
  happened: string;
  version: string;
}

/** @description An empty form. */
export function emptyDraft(): ReportDraft {
  return { project: null, type: null, impact: null, description: '', name: '', place: '', happened: '', version: '' };
}

@Injectable({ providedIn: 'root' })
export class HelpdeskPublicService {
  private readonly http = inject(HttpClient);
  private readonly data = inject(PublicDataService);
  private readonly localization = inject(LocalizationService);

  /** The answer about the installation, asked once. */
  private installed$: Observable<boolean> | null = null;

  /**
   * @description Whether the Helpdesk runs on this installation. Only the 404 of the API means no;
   *   any other failure lets the page open (it reports the problem itself).
   */
  isInstalled(): Observable<boolean> {
    return this.installed$ ??= this.data.get('helpdesk/public/status', undefined, undefined, SKIP_ADMIN_AUTH_CONTEXT).pipe(
      map(() => true),
      catchError(err => of(err?.status !== 404)),
      shareReplay(1),
    );
  }

  /** @description The current entry; null = none. */
  session(): Observable<HelpdeskEntry | null> {
    return this.data.get<HelpdeskEntry>('helpdesk/public/session', undefined, undefined, SKIP_ADMIN_AUTH_CONTEXT).pipe(
      catchError(err => err?.status === 401 ? of(null) : throwError(() => err)),
    );
  }

  /**
   * @description Entry with the support code.
   * @param body code, email and the fields of the captcha.
   */
  enterCode(body: Record<string, unknown>): Observable<HelpdeskEntry> {
    return this.post<HelpdeskEntry>('code', body);
  }

  /**
   * @description Asks for a link to the e-mail (the answer never tells whether the address is known).
   * @param body email and the fields of the captcha.
   */
  requestLink(body: Record<string, unknown>): Observable<unknown> {
    return this.post('link', body);
  }

  /**
   * @description Opens the link of the e-mail.
   * @param token Token of the address.
   */
  openLink(token: string): Observable<HelpdeskEntry> {
    return this.post<HelpdeskEntry>('open', { token });
  }

  /** @description Ends the entry. */
  leave(): Observable<unknown> {
    return this.http.delete(`${environment.base_api_url}/helpdesk/public/session`, { context: SKIP_ADMIN_AUTH_CONTEXT });
  }

  /**
   * @description Sends a report.
   * @param draft Values of the form.
   * @param files Attachments.
   * @returns The number of the report.
   */
  send(draft: ReportDraft, files: readonly File[]): Observable<{ number: string }> {
    const body = new FormData();
    for (const [key, value] of Object.entries(draft)) {
      if (value !== null && String(value).trim() !== '') body.append(key, String(value).trim());
    }
    body.append('lang', this.localization.getCurrentLanguage());
    files.forEach(file => body.append('attachments[]', file));
    return this.data.post<{ number: string }>('helpdesk/public/tickets', body, undefined, SKIP_ADMIN_AUTH_CONTEXT);
  }

  /** @description The reports the entry may see, the last changed first. */
  tickets(): Observable<PublicTicket[]> {
    return this.data.get<PublicTicket[]>('helpdesk/public/tickets', undefined, undefined, SKIP_ADMIN_AUTH_CONTEXT);
  }

  /**
   * @description One report with its answers.
   * @param number Number of the report.
   */
  ticket(number: string): Observable<PublicTicket> {
    return this.data.get<PublicTicket>(`helpdesk/public/tickets/${encodeURIComponent(number)}`, undefined, undefined, SKIP_ADMIN_AUTH_CONTEXT);
  }

  /**
   * @description Sends an answer.
   * @param number Number of the report.
   * @param text The answer.
   * @param files Attachments.
   * @returns The report with the answer.
   */
  answer(number: string, text: string, files: readonly File[]): Observable<PublicTicket> {
    const body = new FormData();
    body.append('body', text);
    files.forEach(file => body.append('attachments[]', file));
    return this.data.post<PublicTicket>(`helpdesk/public/tickets/${encodeURIComponent(number)}/messages`, body, undefined, SKIP_ADMIN_AUTH_CONTEXT);
  }

  /** @description POST with the language of the page. */
  private post<T>(path: string, body: Record<string, unknown>): Observable<T> {
    return this.data.post<T>(`helpdesk/public/${path}`, { ...body, lang: this.localization.getCurrentLanguage() }, undefined, SKIP_ADMIN_AUTH_CONTEXT);
  }
}

/**
 * @description A date and time in the language of the page.
 * @param value ISO time of the API.
 * @param lang Translation code of the language.
 */
export function formatMoment(value: string, lang: string): string {
  return new Intl.DateTimeFormat(lang === 'cz' ? 'cs-CZ' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value));
}

/**
 * @description Texts of the uploader from the texts of the module.
 * @param texts Section `uploader`.
 */
export function uploaderTexts(texts: Record<string, string> | null | undefined): Partial<MultiFileUploadTexts> {
  const t = texts ?? {};
  return {
    limitsHint: t['limits_hint'], dropzoneLabel: t['dropzone_label'], errorMaxFiles: t['error_max_files'], errorFileTooLarge: t['error_file_too_large'], errorFileType: t['error_file_type'],
    allowedTypesHint: t['allowed_types_hint'], errorTotalSizeExceeded: t['error_total_size'], totalLabel: t['total_label'], totalNewSuffix: ' ({size})',
  };
}

/**
 * @description Key of the text (section `errors`) of a refusal of the API.
 * @param err Error of the request.
 */
export function helpdeskErrorKey(err: any): string {
  if (err?.name === 'CaptchaUnavailableError' || err?.error?.captcha_required) return 'captcha';
  if (err?.error?.error_code === 'CODE_UNKNOWN') return 'code';
  if (err?.error?.error_code === 'LINK_INVALID') return 'link';
  if (err?.error?.error_code === 'PROJECT_CLOSED') return 'closed';
  if (err?.status === 0) return 'network';
  if (err?.status === 401) return 'expired';
  if (err?.status === 413) return 'too_large';
  if (err?.status === 429) return 'too_many_requests';
  if (err?.status === 422) {
    const fields = Object.keys(err?.error?.errors ?? {});
    if (fields.some(field => field.startsWith('attachments'))) return 'attachments';
    return fields.includes('email') ? 'email' : 'check_fields';
  }
  return 'generic';
}
