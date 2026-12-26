/**
 * @file invoice-settings-modal.component.ts
 * @path src/app/apps/shop/admin/invoices/invoice-settings-modal/invoice-settings-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window with the settings of the invoices: issued automatically or by hand, when, how they are numbered, what is printed on them
 *   and the exchange rates. It says what the
 *   company still has to fill in.
 * @dependencies AdminModalComponent, DataHandler (GET / PUT shop/invoices/settings), ShopInvoicesService (sample)
 */

import { ChangeDetectionStrategy, Component, EventEmitter, OnInit, Output, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { finalize } from 'rxjs';

import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { InvoiceKind, ShopInvoicesService } from '../../shared/shop-invoices.service';

/** When the documents are issued; null = by the VAT registration of the seller. */
export type InvoiceTiming = 'payment' | 'delivery' | 'payment_documents' | null;

/** Settings as the API stores them (InvoiceSettings::DEFAULTS). */
export interface InvoiceSettings {
  auto: boolean;
  timing: InvoiceTiming;
  send: boolean;
  prefixes: Record<InvoiceKind, string>;
  digits: number;
  due_days: number;
  register: string | null;
  issued_by: string | null;
  note: string | null;
  show_logo: boolean;
}

/** Answer of the API. */
export interface InvoiceSettingsAnswer {
  settings: InvoiceSettings;
  vat_payer: boolean;
  /** What is not filled in yet: company_name, address, ico, dic (company profile), register (here). */
  missing: string[];
  /** Order in the series the next documents get. */
  next: Record<InvoiceKind, number>;
  year: string;
  /** Other currencies the shop sells in, with the rate of today. */
  rates: { currency: string; rate: number | null; published: string | null }[];
}

/** Endpoint of the settings. */
export const INVOICE_SETTINGS_URL = 'shop/invoices/settings';

/**
 * @description Popup of the settings.
 * @usage <app-invoice-settings-modal (closed)="…" />
 */
@Component({
  selector: 'app-invoice-settings-modal',
  standalone: true,
  imports: [FormsModule, RouterLink, AdminModalComponent, AsksUnsavedDirective],
  templateUrl: './invoice-settings-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', './invoice-settings-modal.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class InvoiceSettingsModalComponent implements OnInit {
  @Output() closed = new EventEmitter<void>();

  readonly i18n = inject(AdminLocalizationService);
  readonly invoices = inject(ShopInvoicesService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);

  /** Edited settings (null while loading). */
  readonly answer = signal<InvoiceSettingsAnswer | null>(null);
  readonly saving = signal(false);
  readonly kinds: InvoiceKind[] = ['invoice', 'payment', 'credit'];

  ngOnInit(): void {
    this.dataHandler.get<InvoiceSettingsAnswer>(INVOICE_SETTINGS_URL).subscribe({ next: answer => this.answer.set(answer), error: () => this.closed.emit() });
  }

  /** @description Text of the section. */
  t(key: string): string {
    return this.invoices.t(key);
  }

  /** @description Kinds the seller issues: only a VAT payer documents a received payment. */
  shownKinds(answer: InvoiceSettingsAnswer): InvoiceKind[] {
    return this.kinds.filter(kind => kind !== 'payment' || answer.vat_payer);
  }

  /** @description Ways to choose from, the recommended one first. */
  timings(answer: InvoiceSettingsAnswer): InvoiceTiming[] {
    return answer.vat_payer ? [null, 'payment', 'delivery'] : [null, 'delivery'];
  }

  /** @description Name of a way; the recommended one says what it does for this seller. */
  timingText(answer: InvoiceSettingsAnswer, timing: InvoiceTiming, part = ''): string {
    return this.t(`timing_${timing ?? (answer.vat_payer ? 'payment_documents' : 'payment')}${part}`);
  }

  /** @description Parts of the company profile that are not filled in. */
  missingInProfile(answer: InvoiceSettingsAnswer): string {
    return answer.missing.filter(key => key !== 'register').map(key => this.t(`missing_${key}`)).join(', ');
  }

  /** @description The number of the next document as it will be printed. */
  example(answer: InvoiceSettingsAnswer, kind: InvoiceKind): string {
    return `${answer.settings.prefixes[kind] ?? ''}${answer.year}${String(answer.next[kind] ?? 1).padStart(answer.settings.digits || 4, '0')}`;
  }

  /** @description Today's rate of the bank for people: "24,470 (z 23. 12. 2026)". */
  rateText(rate: InvoiceSettingsAnswer['rates'][number]): string {
    if (rate.rate === null || !rate.published) return this.t('rate_unknown');
    const day = new Intl.DateTimeFormat(this.i18n.getDateLocale(), { timeZone: 'UTC' }).format(new Date(rate.published));
    return `${new Intl.NumberFormat(this.i18n.getDateLocale(), { minimumFractionDigits: 3, maximumFractionDigits: 5 }).format(rate.rate)} (${this.t('rate_of').replace('{day}', day)})`;
  }

  /** @description Prefixes the API takes: letters first, each kind another one. */
  prefixesValid(answer: InvoiceSettingsAnswer): boolean {
    const used = this.kinds.map(kind => (answer.settings.prefixes[kind] ?? '').toLowerCase());
    return used.every(prefix => /^[a-z][a-z0-9/-]{0,9}$/.test(prefix)) && new Set(used).size === used.length;
  }

  /** @description Saves the settings; the window stays open until the API agrees. */
  save(): void {
    const answer = this.answer();
    if (!answer || this.saving() || !this.prefixesValid(answer)) return;
    this.saving.set(true);
    this.dataHandler.put<InvoiceSettingsAnswer>(INVOICE_SETTINGS_URL, { ...answer.settings, next: answer.next }).pipe(finalize(() => this.saving.set(false))).subscribe({
      next: () => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t('settings_saved'), 'success');
        this.closed.emit();
      },
      // The message of the refusal is shown by the data handler; the window stays open.
      error: () => undefined,
    });
  }
}
