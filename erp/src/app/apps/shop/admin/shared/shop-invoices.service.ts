/**
 * @file shop-invoices.service.ts
 * @path src/app/apps/shop/admin/shared/shop-invoices.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Work with the issued documents shared by the list of the invoices and the detail of an order: the PDF, sending, issuing by hand, the export for the accountant.
 * @dependencies DataHandler (shop/invoices, shop/orders/{id}/invoices), HttpClient (the PDF), PermissionService, ShopFeaturesService
 */

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, catchError, from, map, tap } from 'rxjs';

import { environment } from '../../../../../environments/environment';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { saveBlob } from '../../../../shared/utils/save-blob';
import { ShopFeaturesService } from './shop-features.service';

/** Kinds of the documents: the invoice, a received payment, a correction. */
export type InvoiceKind = 'invoice' | 'payment' | 'credit';

/** An issued document (API ShopInvoiceResource). */
export interface ShopInvoice {
  id: number;
  kind: InvoiceKind;
  number: string;
  order_id: number;
  order_number: string;
  customer: string | null;
  without_vat: boolean;
  issued_on: string;
  supplied_on: string;
  due_on: string | null;
  currency: string;
  /** What the document adds to the ones before it. */
  total: number;
  /** Whole price of an invoice; null for the other documents. */
  price?: number | null;
  vat: number;
  to_pay: number;
  sent_at: string | null;
}

/** What is in an export: a table, with ISDOC files, with PDFs too. */
export type InvoiceExportContent = 'csv' | 'isdoc' | 'all';

@Injectable({ providedIn: 'root' })
export class ShopInvoicesService {
  private readonly http = inject(HttpClient);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly permissions = inject(PermissionService);
  private readonly features = inject(ShopFeaturesService);

  /** @description The e-shop issues invoices and the account may see them. */
  get canView(): boolean {
    return this.features.on('invoices') && this.permissions.hasPermission('shop-invoices-view');
  }

  /** @description The account may issue and send them. */
  get canUpdate(): boolean {
    return this.canView && this.permissions.hasPermission('shop-invoices-update');
  }

  /** @description Text of the section. */
  t(key: string): string {
    return this.i18n.getValue(`shop-invoices.${key}`);
  }

  /** @description Amount of a document; an invoice after a payment document says what it is a rest of ("€0.00 (of €18.40, …)"). */
  amount(invoice: Pick<ShopInvoice, 'total' | 'price' | 'currency'>): string {
    const money = (amount: number) => new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency: invoice.currency }).format(amount);
    const isRest = invoice.price !== null && invoice.price !== undefined && Math.abs(invoice.price - invoice.total) >= 0.005;
    return isRest ? this.t('amount_rest').replace('{total}', money(invoice.total)).replace('{price}', money(invoice.price!)) : money(invoice.total);
  }

  /** @description Saves the PDF of a document to the computer. */
  download(invoice: Pick<ShopInvoice, 'id' | 'number'>): void {
    this.save(`${invoice.id}/pdf`, `${invoice.number.replace(/[^A-Za-z0-9_-]+/g, '-')}.pdf`).subscribe();
  }

  /** @description Saves a sample with the present settings. */
  downloadSample(): void {
    this.save('sample', `${this.t('sample_file')}.pdf`).subscribe();
  }

  /**
   * @description Saves the documents issued in a period for the accountant.
   * @param first First day (YYYY-MM-DD).
   * @param last Last day.
   * @param content What to put in.
   * @returns true = saved, false = a message says why not.
   */
  export(first: string, last: string, content: InvoiceExportContent): Observable<boolean> {
    return this.save(`export?${new URLSearchParams({ from: first, to: last, content })}`, `faktury-${first}-${last}.${content === 'csv' ? 'csv' : 'zip'}`);
  }

  /** @description Loads a file and saves it; a failure is explained. */
  private save(path: string, name: string): Observable<boolean> {
    return this.http.get(`${environment.base_api_url}/shop/invoices/${path}`, { responseType: 'blob' }).pipe(
      map(blob => { saveBlob(blob, name); return true; }),
      catchError((error: HttpErrorResponse) => from(this.reasonOf(error)).pipe(map(reason => {
        this.alert.open(this.i18n.getValue('shared.error'), reason, 'danger');
        return false;
      }))),
    );
  }

  /** @description Why a file did not come: the answer to a request for a file is a file too, with the code of the reason inside. */
  private async reasonOf(error: HttpErrorResponse): Promise<string> {
    try {
      const code = JSON.parse(await (error.error as Blob).text()).error_code;
      const text = this.i18n.getMergedSection('data-handler')?.['codes']?.[code];
      if (typeof text === 'string') return text;
    } catch { /* not an answer of the API */ }
    return this.t('download_failed');
  }

  /** @description Sends a document to the customer (again). */
  send(invoice: Pick<ShopInvoice, 'id' | 'number'>): Observable<ShopInvoice> {
    return this.dataHandler.post<ShopInvoice>(`shop/invoices/${invoice.id}/send`, {}).pipe(tap(() => this.done('sent_message', invoice.number)));
  }

  /**
   * @description Issues what is missing for an order.
   * @param orderId Order.
   * @param again Cancel the present documents and issue new ones with the present data.
   */
  issue(orderId: number, again = false): Observable<ShopInvoice[]> {
    return this.dataHandler.post<ShopInvoice[]>(`shop/orders/${orderId}/invoices`, again ? { again } : {}).pipe(tap(issued => this.done('issued_message', issued.map(invoice => invoice.number).join(', '))));
  }

  /** @description Says what happened. */
  private done(key: string, number: string): void {
    this.alert.open(this.i18n.getValue('shared.success'), this.t(key).replace('{number}', number), 'success');
  }
}
