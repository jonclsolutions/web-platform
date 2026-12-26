/**
 * @file complaint-form-modal.component.ts
 * @path src/app/apps/shop/admin/complaints/complaint-form-modal/complaint-form-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A new complaint or a change of an open one: the order with its goods (or typed goods), the customer, the defect, the
 *   requested settlement and the period.
 * @dependencies AdminModalComponent, complaints.models.ts, API shop/complaints (permission shop-orders-update)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { dayAhead } from '../../purchase-orders/purchase-orders.models';
import { COMPLAINT_DAYS, Complaint, ComplaintOrder, DEMANDS, dayAfter } from '../complaints.models';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';

/**
 * @description Popup of a complaint.
 * @usage <app-complaint-form-modal [orderNumber]="'2026120001'" (closed)="…($event)" /> or [complaint]="open" - emits the saved complaint, null = given up.
 */
@Component({
  selector: 'app-complaint-form-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, AdminModalComponent],
  templateUrl: './complaint-form-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../../../../admin/shared-styles/badge.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', '../../purchase-orders/purchase-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ComplaintFormModalComponent implements OnInit {
  /** The changed complaint, null = a new one. */
  @Input() complaint: Complaint | null = null;
  /** Number of the order the new complaint is about. */
  @Input() orderNumber = '';
  @Output() closed = new EventEmitter<Complaint | null>();

  readonly demands = DEMANDS;
  readonly today = dayAhead(0);
  /** The found order, null = goods typed by hand. */
  order: ComplaintOrder | null = null;
  orderItemId = '';
  /** The number was looked up and is not in the e-shop. */
  notFound = false;
  searching = false;
  form = { product_name: '', quantity: 1 as number | null, name: '', email: '', phone: '', description: '', demand: '', received_on: this.today, due_on: dayAfter(this.today, COMPLAINT_DAYS), note: '' };
  notify = true;
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  ngOnInit(): void {
    const complaint = this.complaint;
    if (complaint) {
      this.form = {
        product_name: complaint.product_name, quantity: complaint.quantity, name: complaint.name, email: complaint.email ?? '', phone: complaint.phone ?? '',
        description: complaint.description, demand: complaint.demand, received_on: complaint.received_on, due_on: complaint.due_on, note: complaint.note ?? '',
      };
    } else if (this.orderNumber) {
      this.findOrder();
    }
  }

  /** @description Text of the section `shop-complaints`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-complaints.${key}`);
  }

  /** @description Another number was typed: the found order does not belong to it any more. */
  onNumberChange(): void {
    this.order = null;
    this.orderItemId = '';
    this.notFound = false;
  }

  /** @description Looks the order up and takes the customer and the goods from it. */
  findOrder(): void {
    const number = this.orderNumber.trim();
    if (!number || this.searching || this.order) return;
    this.searching = true;
    this.dataHandler.get<ComplaintOrder | null>(`shop/complaints/order?number=${encodeURIComponent(number)}`)
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => { this.searching = false; this.cd.markForCheck(); })).subscribe({
        next: order => {
          if (number !== this.orderNumber.trim()) return; // changed meanwhile
          this.notFound = !order;
          if (!order) return;
          this.order = order;
          this.orderItemId = order.items.length === 1 ? String(order.items[0].id) : '';
          Object.assign(this.form, { name: order.name, email: order.email ?? '', phone: order.phone ?? '' });
        },
        // The message is shown by the data handler.
        error: () => undefined,
      });
  }

  /** @description Day the customer took the goods over. */
  get delivered(): string {
    return this.order?.delivered_at ? new Date(this.order.delivered_at).toLocaleDateString(this.i18n.getDateLocale()) : '';
  }

  /** @description The period follows the day of the complaint. */
  onReceivedChange(): void {
    this.form.due_on = dayAfter(this.form.received_on, COMPLAINT_DAYS);
  }

  /** @description Whether the period is longer than the law allows without an agreement. */
  get isLonger(): boolean {
    return this.form.due_on > dayAfter(this.form.received_on, COMPLAINT_DAYS);
  }

  /** @description Pieces of the chosen goods in the order, null = not known (goods typed by hand). */
  get ordered(): number | null {
    return this.order?.items.find(item => item.id === Number(this.orderItemId))?.quantity ?? null;
  }

  /** @description Whether the complaint can be saved. */
  get valid(): boolean {
    const form = this.form;
    const goods = !!this.complaint || (this.order ? !!this.orderItemId : !!form.product_name.trim());
    return goods && !!form.name.trim() && !!form.description.trim() && !!form.demand && Number.isInteger(form.quantity) && form.quantity! > 0 && form.quantity! <= (this.ordered ?? Infinity)
      && !!form.received_on && form.received_on <= this.today && form.due_on >= form.received_on;
  }

  /** @description Saves the complaint; a new one may be confirmed to the customer. */
  save(): void {
    if (this.saving || !this.valid) return;
    this.saving = true;
    const { product_name, ...form } = this.form;
    const text = (value: string) => value.trim() || null;
    const body = { ...form, name: form.name.trim(), email: text(form.email), phone: text(form.phone), description: form.description.trim(), note: text(form.note) };
    const goods = this.order ? { order_id: this.order.id, order_item_id: Number(this.orderItemId) } : { product_name: product_name.trim() };
    const notify = this.notify && !!body.email;
    const request = this.complaint
      ? this.dataHandler.put<Complaint>(`shop/complaints/${this.complaint.id}`, body)
      : this.dataHandler.post<Complaint>('shop/complaints', { ...body, ...goods, notify });
    request.pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: complaint => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t(!this.complaint && notify ? 'saved_notified' : 'saved_message'), 'success');
        this.closed.emit(complaint);
      },
      // The message of the refusal is shown by the data handler; the entered values stay.
      error: () => undefined,
    });
  }
}
