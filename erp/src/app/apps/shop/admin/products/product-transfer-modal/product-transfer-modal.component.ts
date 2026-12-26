/**
 * @file product-transfer-modal.component.ts
 * @path src/app/apps/shop/admin/products/product-transfer-modal/product-transfer-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window with the goods in a table: download the catalogue, change it in Excel, load it back. The import first shows what would change and what is
 *   wrong; nothing is stored before the person agrees.
 * @dependencies AdminModalComponent, DataHandler (POST shop/products/import, …/commit), HttpClient (GET shop/products/export)
 */

import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, EventEmitter, Output, inject, signal } from '@angular/core';
import { finalize } from 'rxjs';

import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { PermissionService } from '../../../../../core/auth/services/permission.service';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { saveBlob } from '../../../../../shared/utils/save-blob';
import { environment } from '../../../../../../environments/environment';

/** What the check of a table found (ShopProductTransferController::check). */
export interface TransferCheck {
  import_token: number;
  total: number;
  counts: { create: number; update: number; same: number; error: number };
  changed: { row: number; name: string; action: 'create' | 'update'; changes: { field: string; from: unknown; to: unknown }[] }[];
  wrong: { row: number; name: string; problems: { field: string; code: string }[] }[];
  /** Headings that were left out. */
  ignored: string[];
}

/** What the import did. */
export interface TransferResult { created: number; updated: number; skipped: number }

/**
 * @description Popup of the import and export.
 * @usage <app-product-transfer-modal (changed)="refresh()" (closed)="…" />
 */
@Component({
  selector: 'app-product-transfer-modal',
  standalone: true,
  imports: [AdminModalComponent],
  templateUrl: './product-transfer-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../stock/stock-modals.css', './product-transfer-modal.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ProductTransferModalComponent {
  /** Goods were changed. */
  @Output() changed = new EventEmitter<void>();
  @Output() closed = new EventEmitter<void>();

  readonly i18n = inject(AdminLocalizationService);
  private readonly http = inject(HttpClient);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);

  readonly canImport = inject(PermissionService).hasPermission('shop-products-update');
  /** A request is running. */
  readonly busy = signal(false);
  readonly check = signal<TransferCheck | null>(null);
  readonly result = signal<TransferResult | null>(null);

  /** @description Text of the window. */
  t(key: string): string {
    return this.i18n.getValue(`shop-transfer.${key}`);
  }

  /** @description Text with the values of its placeholders. */
  text(key: string, values: Record<string, unknown>): string {
    return this.t(key).replace(/\{(\w+)\}/g, (all, name: string) => String(values[name] ?? all));
  }

  /** @description Name of a column; prices have their currency. */
  field(name: string): string {
    return name.startsWith('price_') ? `${this.t('field_price')} ${name.slice(6)}` : this.t(`field_${name}`);
  }

  /** @description A value for people. */
  value(value: unknown): string {
    if (value === null || value === undefined || value === '') return '–';
    if (typeof value === 'boolean') return this.i18n.getValue(value ? 'shared.yes' : 'shared.no');
    return typeof value === 'number' ? new Intl.NumberFormat(this.i18n.getDateLocale(), { maximumFractionDigits: 4 }).format(value) : String(value);
  }

  /** @description Saves the catalogue as a table. */
  download(): void {
    if (this.busy()) return;
    this.busy.set(true);
    const lang = this.i18n.getDateLocale().startsWith('cs') ? 'cz' : 'en';
    this.http.get(`${environment.base_api_url}/shop/products/export?lang=${lang}`, { responseType: 'blob' }).pipe(finalize(() => this.busy.set(false))).subscribe({
      next: blob => saveBlob(blob, `${this.t('file_name')}.csv`),
      error: () => this.alert.open(this.i18n.getValue('shared.error'), this.t('export_failed'), 'danger')
    });
  }

  /** @description Checks the chosen table; nothing is stored. */
  choose(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = ''; // the same file can be chosen again after a correction
    if (!file || this.busy()) return;
    const body = new FormData();
    body.append('file', file);
    this.busy.set(true);
    this.dataHandler.upload<TransferCheck>('shop/products/import', body).pipe(finalize(() => this.busy.set(false))).subscribe({
      next: check => this.check.set(check),
      // The reason is shown by the data handler.
      error: () => undefined
    });
  }

  /** @description Stores what the check showed. */
  confirm(): void {
    const check = this.check();
    if (!check || this.busy()) return;
    this.busy.set(true);
    this.dataHandler.post<TransferResult>('shop/products/import/commit', { import_token: check.import_token }).pipe(finalize(() => this.busy.set(false))).subscribe({
      next: result => { this.result.set(result); this.changed.emit(); },
      error: () => this.check.set(null)
    });
  }
}
