/**
 * @file warehouse-select.component.ts
 * @path src/app/apps/shop/admin/shared/warehouse-select/warehouse-select.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Choice of a warehouse or a store in a form; it is not shown in an e-shop with one warehouse. The main one is chosen at first.
 * @dependencies ShopWarehousesService
 */

import { AsyncPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, input, model } from '@angular/core';
import { FormsModule } from '@angular/forms';

import { ShopWarehousesService, Warehouse } from '../shop-warehouses.service';

/**
 * @description Select of the places.
 * @usage <app-warehouse-select fieldId="receipt-warehouse" [label]="t('label_warehouse')" [(value)]="warehouseId" /> - value null = nothing chosen (one warehouse only).
 */
@Component({
  selector: 'app-warehouse-select',
  standalone: true,
  imports: [AsyncPipe, FormsModule],
  template: `
    @if (places$ | async; as places) {
      @if (places.length) {
        <div class="form-group">
          <label [for]="fieldId()">{{ label() }}</label>
          <select [id]="fieldId()" [name]="fieldId()" [ngModel]="value() ?? first(places)" (ngModelChange)="value.set($event)" [ngModelOptions]="{ standalone: true }">
            @if (emptyLabel()) { <option [ngValue]="null">{{ emptyLabel() }}</option> }
            @for (place of offered(places); track place.id) { <option [ngValue]="place.id">{{ place.name }}</option> }
          </select>
        </div>
      }
    }
  `,
  styles: ':host:empty { display: none; }',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class WarehouseSelectComponent {
  readonly fieldId = input.required<string>();
  readonly label = input.required<string>();
  /** Text of the choice "not said"; without it the main place is chosen at first. */
  readonly emptyLabel = input('');
  /** Also the places the account does not take care of (goods may go there). */
  readonly everywhere = input(false);
  /** Id of the chosen place, null = nothing chosen yet. */
  readonly value = model<number | null>(null);

  readonly places$ = inject(ShopWarehousesService).places$;

  /** @description Offered places. */
  offered(places: Warehouse[]): Warehouse[] {
    return this.everywhere() ? places : places.filter(place => place.mine !== false);
  }

  /**
   * @description The place chosen at first: the main one, for an account without it the first of its own - then the form gets it at once, because the
   *   API needs to know it.
   */
  first(places: Warehouse[]): number | null {
    if (this.emptyLabel()) return null;
    const offered = this.offered(places);
    const main = offered.find(place => place.is_main);
    if (!main && offered[0] && this.value() === null) queueMicrotask(() => this.value.set(this.value() ?? offered[0].id));
    return (main ?? offered[0])?.id ?? null;
  }
}
