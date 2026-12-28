/**
 * @file helpdesk.models.ts
 * @path src/app/apps/helpdesk/admin/helpdesk.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shapes and shared rules of the Helpdesk pages: a project of a client with its
 *   contacts, the answer with a new key of the button, the kinds of a project, the domain as the API
 *   takes it,
 *   the reports with their messages.
 * @dependencies api/app/Apps/Helpdesk (ProjectResource, TicketResource, SaveProjectRequest).
 */

/** Kinds of the solution (HelpdeskProject::TYPES of the API). */
export const PROJECT_TYPES = ['web', 'admin', 'mobile', 'desktop', 'other'] as const;
export type ProjectType = typeof PROJECT_TYPES[number];

/** A person of the client who may report. */
export interface ProjectContact {
  name: string;
  email: string;
}

/** A project of a client (ProjectResource). */
export interface HelpdeskProject {
  id: number;
  /** Permanent id (hdp_…), never changes. */
  public_id: string;
  name: string;
  client: string;
  type: ProjectType;
  domain: string | null;
  note: string | null;
  status: 'open' | 'closed';
  is_closed: boolean;
  closed_at: string | null;
  /** `button` = has a key of the button, `code` = reports only with the support code / e-mail. */
  connection: 'button' | 'code';
  key_changed_at: string | null;
  key_used_at: string | null;
  /** Only for an account that manages the projects. */
  support_code?: string;
  support_code_changed_at: string | null;
  contacts_count?: number;
  contacts?: ProjectContact[];
  created_at: string | null;
  updated_at: string | null;
}

/** Answer with a new key of the button - the only place that has it. */
export interface ProjectWithKey {
  project: HelpdeskProject;
  key: string;
}

/** Limits of the form (SaveProjectRequest and config/helpdesk of the API). */
export const LINE_MAX = 160;
export const NOTE_MAX = 2000;
export const CONTACTS_MAX = 20;

/** A host name - the same rule as the API (SaveProjectRequest::DOMAIN_PATTERN). */
export const DOMAIN_PATTERN = /^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/;

/** A rough check of an address - the API decides. */
export const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/**
 * @description A domain as the API takes it: lower case, diacritics turned into the ASCII form by
 *   the URL parser of the browser; anything that is no host name is returned as typed, so
 *   DOMAIN_PATTERN refuses it.
 * @param value Typed domain.
 * @returns The domain to check and send.
 */
export function asciiDomain(value: string): string {
  const domain = value.trim().toLowerCase();
  if (!domain || /[\s/:@?#]/.test(domain) || /^[\x00-\x7f]*$/.test(domain)) return domain;
  try {
    return new URL(`http://${domain}`).hostname;
  } catch {
    return domain;
  }
}

/** States, kinds, impacts and priorities of a report (HelpdeskTicket of the API). */
export const TICKET_STATUSES = ['new', 'in_progress', 'waiting', 'resolved'] as const;
export type TicketStatus = typeof TICKET_STATUSES[number];
export const TICKET_TYPES = ['bug', 'question', 'mismatch', 'idea'] as const;
export const TICKET_IMPACTS = ['blocked', 'limited', 'minor'] as const;
export const TICKET_PRIORITIES = ['high', 'normal', 'low'] as const;
export type TicketPriority = typeof TICKET_PRIORITIES[number];

/** Longest answer (SubmitTicketRequest::DESCRIPTION_MAX of the API). */
export const MESSAGE_MAX = 5000;

/** An attachment with its short-lived links (CoreAttachmentResource). */
export interface TicketAttachment {
  id: number;
  original_filename: string;
  size_bytes: number;
  download_url: string | null;
  view_url: string | null;
}

/** A message of a report. */
export interface TicketMessage {
  id: number;
  author: 'client' | 'team';
  author_name: string;
  /** A note of the team - the client never sees it. */
  is_internal: boolean;
  body: string;
  attachments: TicketAttachment[];
  created_at: string;
}

/** A report (TicketResource) - the row of the list; the detail has the optional values too. */
export interface HelpdeskTicket {
  id: number;
  number: string;
  project_id: number | null;
  project_name: string | null;
  client: string | null;
  source: 'code' | 'email';
  is_verified: boolean;
  type: typeof TICKET_TYPES[number];
  impact: typeof TICKET_IMPACTS[number] | null;
  priority: TicketPriority;
  status: TicketStatus;
  summary: string;
  reporter_name: string;
  reporter_email: string;
  created_at: string;
  updated_at: string;
  resolved_at: string | null;
  description?: string;
  place?: string | null;
  happened?: string | null;
  version?: string | null;
  browser?: string | null;
  attachments?: TicketAttachment[];
  messages?: TicketMessage[];
}
