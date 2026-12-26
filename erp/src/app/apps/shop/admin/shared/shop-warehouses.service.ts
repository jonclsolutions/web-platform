/**
 * @file shop-warehouses.service.ts
 * @path src/app/apps/shop/admin/shared/shop-warehouses.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Warehouses and stores for the choices, columns and filters of the forms and lists. An e-shop with one warehouse gets none of them, so nothing asks
 *   where the goods are.
 * @dependencies DataHandler (shop/warehouses), ShopFeaturesService
 */

import { Injectable, inject } from '@angular/core';
import { BehaviorSubject, Observable } from 'rxjs';

import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { DataHandler } from '../../../../core/services/data-handler.service';
import * as Core from '../../../../shared/imports/core-providers';
import { ShopFeaturesService } from './shop-features.service';

/** A warehouse or a store. */
export interface Warehouse {
  id: number;
  name: string;
  type: 'warehouse' | 'store';
  /** The one that always exists. */
  is_main: boolean;
  address: string | null;
  /** Customers pick orders up here. */
  pickup: boolean;
  /** The signed-in account may work with it (an account can be limited to some places). */
  mine?: boolean;
}

@Injectable({ providedIn: 'root' })
export class ShopWarehousesService {
  private readonly dataHandler = inject(DataHandler);
  private readonly features = inject(ShopFeaturesService);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly loadedPlaces = new BehaviorSubject<Warehouse[]>([]);
  private loaded = false;

  /** @description The places in the order they are used; [] when there is only one. */
  get places$(): Observable<Warehouse[]> {
    if (!this.loaded) this.reload();
    return this.loadedPlaces.asObservable();
  }

  /** @description The places loaded so far. */
  get places(): Warehouse[] {
    return this.loadedPlaces.value;
  }

  /** @description The places the account works with. */
  get mine(): Warehouse[] {
    return this.places.filter(place => place.mine !== false);
  }

  /** @description Loads the places again (quietly - without them the forms only do not ask). */
  reload(): void {
    this.loaded = true;
    if (!this.features.on('warehouses')) { this.loadedPlaces.next([]); return; }
    this.dataHandler.getInBackground<Warehouse[]>('shop/warehouses?no_pagination=true').subscribe({
      next: places => this.loadedPlaces.next(Array.isArray(places) && places.length > 1 ? places : []),
      error: () => { this.loaded = false; }
    });
  }

  /** @description A list with the column of the place behind the first one, when there are more places. */
  withColumn(columns: Core.ColumnDefinition[]): Core.ColumnDefinition[] {
    return this.places.length ? [columns[0], { key: 'warehouse.name', header: this.label, type: 'text', mobile: 'meta' }, ...columns.slice(1)] : columns;
  }

  /** @description The filter with the choice of the place at its beginning, when there are more places. */
  withFilter(columns: Core.FilterColumns[]): Core.FilterColumns[] {
    const options = this.mine.map(place => ({ value: String(place.id), label: place.name }));
    return this.places.length ? [{ key: 'warehouse_id', quick: true, header: this.label, type: 'select', options, placeholder: this.i18n.getValue('shop-warehouses.all_places'), canSort: false }, ...columns] : columns;
  }

  /** @description Label of the place. */
  private get label(): string {
    return this.i18n.getValue('shop-warehouses.label_place');
  }
}
