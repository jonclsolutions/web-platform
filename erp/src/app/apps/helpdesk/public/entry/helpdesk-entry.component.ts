/**
 * @file helpdesk-entry.component.ts
 * @path src/app/apps/helpdesk/public/entry/helpdesk-entry.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The entry to the Helpdesk: the support code with an address for the answer, or a link
 *   sent to the e-mail of a contact; who has neither sees the phone and the e-mail. One captcha
 *   serves both forms (a token is used once - reset after every request).
 * @dependencies HelpdeskPublicService, CaptchaComponent.
 */

import { ChangeDetectionStrategy, Component, ViewChild, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { switchMap } from 'rxjs';
import { CaptchaComponent } from '../../../../shared/components/captcha/captcha.component';
import { HelpdeskEntry, HelpdeskPublicService, helpdeskErrorKey } from '../helpdesk-public.service';

/** A rough check of an address - the API decides. */
const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

@Component({
  selector: 'app-helpdesk-entry',
  standalone: true,
  imports: [FormsModule, CaptchaComponent],
  templateUrl: './helpdesk-entry.component.html',
  styleUrls: ['../helpdesk-theme.css', './helpdesk-entry.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class HelpdeskEntryComponent {
  private readonly helpdesk = inject(HelpdeskPublicService);

  /** Texts `entry` and `errors` of the module. */
  readonly texts = input<Record<string, string> | null>(null);
  readonly errorTexts = input<Record<string, string> | null>(null);
  /** Contacts of the company. */
  readonly email = input('');
  readonly phone = input('');
  /** Someone is in. */
  readonly entered = output<HelpdeskEntry>();

  @ViewChild(CaptchaComponent) captcha!: CaptchaComponent;

  readonly code = signal('');
  readonly codeEmail = signal('');
  readonly linkEmail = signal('');
  /** The form being sent. */
  readonly sending = signal<'code' | 'link' | null>(null);
  /** The refusal and the form it belongs to (key of `errors`). */
  readonly error = signal<{ form: 'code' | 'link'; key: string } | null>(null);
  /** Address a link was asked for. */
  readonly linkSentTo = signal('');

  /** @description Enters with the code. */
  submitCode(): void {
    if (this.sending()) return;
    const code = this.code().trim();
    const email = this.codeEmail().trim();
    if (!code) return this.error.set({ form: 'code', key: 'code_required' });
    if (!EMAIL_PATTERN.test(email)) return this.error.set({ form: 'code', key: 'email' });
    this.begin('code');
    this.captcha.nextToken().pipe(switchMap(token => this.helpdesk.enterCode({ code, email, ...this.captcha.fields(token) }))).subscribe({
      next: entry => {
        this.sending.set(null);
        // null = the honeypot (204)
        if (entry) this.entered.emit(entry);
      },
      error: err => this.refused('code', err),
    });
  }

  /** @description Asks for a link. */
  submitLink(): void {
    if (this.sending()) return;
    const email = this.linkEmail().trim();
    if (!EMAIL_PATTERN.test(email)) return this.error.set({ form: 'link', key: 'email' });
    this.begin('link');
    this.captcha.nextToken().pipe(switchMap(token => this.helpdesk.requestLink({ email, ...this.captcha.fields(token) }))).subscribe({
      next: () => {
        this.sending.set(null);
        this.linkSentTo.set(email);
        this.captcha.reset();
      },
      error: err => this.refused('link', err),
    });
  }

  /**
   * @description Text of the refusal of a form ('' = none).
   * @param form The form.
   */
  errorOf(form: 'code' | 'link'): string {
    const error = this.error();
    return error?.form === form ? this.errorTexts()?.[error.key] ?? this.errorTexts()?.['generic'] ?? '' : '';
  }

  /** @description The confirmation of a sent link. */
  get linkSentText(): string {
    return (this.texts()?.['link_sent'] ?? '').replace('{email}', this.linkSentTo());
  }

  /** @description Address of the phone. */
  get phoneHref(): string {
    return `tel:${this.phone().replace(/\s/g, '')}`;
  }

  /** @description A form is being sent. */
  private begin(form: 'code' | 'link'): void {
    this.sending.set(form);
    this.error.set(null);
  }

  /** @description A refusal: its text and a new captcha. */
  private refused(form: 'code' | 'link', err: unknown): void {
    this.sending.set(null);
    this.captcha.reset();
    this.error.set({ form, key: helpdeskErrorKey(err) });
  }
}
