/**
 * @file withdrawal.component.ts
 * @path src/app/apps/shop/public/withdrawal/withdrawal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Withdrawal from the contract online (/shop/withdrawal; Directive 2011/83/EU Art. 11a,
 *   § 1830a of the Czech Civil Code): the consumer fills in the name, the order number and the
 *   e-mail, checks the statement and sends it by a second button; the page then shows the date and
 *   time and the API sends the confirmation by e-mail.
 * @note Available also during maintenance of the e-shop (the route has no maintenance guard) and
 *   without signing in. Nothing more than the law allows is asked for. The page says the same
 *   whether the order exists or not.
 * @dependencies BasePublicComponent (texts `withdrawal`, site settings), ShopPublicService,
 *   CaptchaComponent, publicFormErrorKey.
 */

import { ChangeDetectionStrategy, Component, ElementRef, ViewChild, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { switchMap } from 'rxjs/operators';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { CaptchaComponent } from '../../../../shared/components/captcha/captcha.component';
import { publicFormErrorKey } from '../../../../shared/utils/public-form-errors';
import { ShopPublicService } from '../components/services/public-data.service';

/** Fields of the statement that are checked. */
type WithdrawalField = 'name' | 'orderNumber' | 'email' | 'scope';

/** Longest values - the column sizes of the API. */
const MAX_LENGTH: Record<WithdrawalField, number> = { name: 200, orderNumber: 50, email: 150, scope: 1000 };

/** API field → field of the form (422). */
const API_FIELDS: Record<string, WithdrawalField> = { name: 'name', order_number: 'orderNumber', email: 'email', scope: 'scope' };

/**
 * @description Page of the withdrawal: form → check of the statement → receipt.
 * @usage Route `withdrawal` of the e-shop; `?order=<number>` (link of the order confirmation) fills in the number.
 */
@Component({
  selector: 'app-shop-withdrawal',
  standalone: true,
  imports: [FormsModule, RouterLink, CaptchaComponent],
  templateUrl: './withdrawal.component.html',
  styleUrls: ['../shared-styles/theme.css', './withdrawal.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class WithdrawalComponent extends BasePublicComponent {
  protected readonly translationKey = 'withdrawal';
  protected override readonly loadSiteSettings = true;

  @ViewChild(CaptchaComponent) private captcha!: CaptchaComponent;
  @ViewChild('stepHeading') private stepHeading?: ElementRef<HTMLElement>;

  private readonly shop = inject(ShopPublicService);
  private readonly route = inject(ActivatedRoute);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);

  /** form = filling in, review = check of the statement, done = received. */
  readonly step = signal<'form' | 'review' | 'done'>('form');
  readonly sending = signal(false);
  /** Error of the sending shown above the button ('' = none). */
  readonly sendError = signal('');
  /** Moment of sending confirmed by the API (ISO). */
  readonly submittedAt = signal<string | null>(null);
  /** Errors by field ('' = fine). */
  readonly errors = signal<Partial<Record<WithdrawalField, string>>>({});

  readonly form = { name: '', orderNumber: '', email: '', whole: true, scope: '' };
  readonly maxLength = MAX_LENGTH;

  /** @description Takes the order number of the link in the order confirmation. */
  protected override onInit(): void {
    this.form.orderNumber = (this.route.snapshot?.queryParamMap?.get('order') ?? '').slice(0, MAX_LENGTH.orderNumber);
  }

  /**
   * @description Checks one field (on leaving it, or all before the next step).
   * @param field Field of the form.
   * @returns Whether it is filled in correctly.
   */
  check(field: WithdrawalField): boolean {
    const value = this.form[field].trim();
    const texts = this.t?.errors ?? {};
    let error = '';
    if (field === 'scope') error = !this.form.whole && !value ? texts.scope_required : '';
    else if (!value) error = field === 'name' ? texts.name_required : field === 'email' ? texts.email_required : texts.order_required;
    else if (field === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) error = texts.email_invalid;
    this.errors.update(errors => ({ ...errors, [field]: error }));
    return !error;
  }

  /** @description Opens the check of the statement; a wrong field gets the focus. */
  review(): void {
    const wrong = (['name', 'orderNumber', 'email', 'scope'] as WithdrawalField[]).filter(field => !this.check(field));
    if (wrong.length) {
      this.host.nativeElement.querySelector<HTMLElement>(`#withdrawal-${wrong[0]}`)?.focus();
      return;
    }
    this.show('review');
  }

  /** @description Back to the form (the values stay). */
  edit(): void {
    this.sendError.set('');
    this.show('form');
  }

  /** @description Sends the statement; the refused fields go back to the form. */
  confirm(): void {
    if (this.sending()) return;
    this.sending.set(true);
    this.sendError.set('');
    const body = {
      name: this.form.name.trim(), order_number: this.form.orderNumber.trim(), email: this.form.email.trim(),
      scope: this.form.whole ? null : this.form.scope.trim(), lang: this.localizationService.getCurrentLanguage()
    };
    this.captcha.nextToken()
      .pipe(switchMap(token => this.shop.sendWithdrawal({ ...body, ...this.captcha.fields(token) })))
      .subscribe({
        next: (receipt) => {
          this.sending.set(false);
          this.submittedAt.set(receipt?.submitted_at ?? new Date().toISOString());
          this.show('done');
        },
        error: (error) => {
          this.sending.set(false);
          this.captcha.reset(); // a token is single-use
          this.explain(error);
        }
      });
  }

  /**
   * @description Text of a refusal: wrong fields are marked in the form; everything else says that the
   *   withdrawal was not sent and that it can be sent by e-mail too - the consumer must not be left
   *   without a way.
   * @param error Error of the request.
   */
  private explain(error: any): void {
    const refused = error?.status === 422 && error?.error?.errors ? Object.keys(error.error.errors).filter(key => API_FIELDS[key]) : [];
    if (refused.length) {
      this.errors.set(Object.fromEntries(refused.map(key => [API_FIELDS[key], this.t?.errors?.invalid_value ?? ''])));
      this.show('form');
      return;
    }
    const kind = publicFormErrorKey(error);
    const texts = this.t?.errors ?? {};
    this.sendError.set((kind === 'captcha' ? texts.captcha_failed : kind === 'email_limit' || error?.status === 429 ? texts.too_many : texts.failed) ?? '');
  }

  /** @description Date and time of sending in the language and the zone of the visitor, with the zone. */
  submittedAtText(): string {
    const iso = this.submittedAt();
    if (!iso) return '';
    const lang = this.localizationService.getCurrentLanguage();
    const options: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit', timeZoneName: 'short' };
    try {
      return new Date(iso).toLocaleString(lang === 'cz' ? 'cs-CZ' : lang, options);
    } catch {
      return new Date(iso).toLocaleString('cs-CZ', options);
    }
  }

  /**
   * @description Shows a step and moves the focus to its heading (screen readers, long pages of a phone).
   * @param step Step to show.
   */
  private show(step: 'form' | 'review' | 'done'): void {
    this.step.set(step);
    this.cdr.detectChanges();
    this.stepHeading?.nativeElement.focus();
    this.stepHeading?.nativeElement.scrollIntoView({ block: 'center' });
  }
}
