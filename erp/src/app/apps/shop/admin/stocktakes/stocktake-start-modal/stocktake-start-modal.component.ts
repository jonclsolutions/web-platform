/**
 * @file stocktake-start-modal.component.ts
 * @path src/app/apps/shop/admin/stocktakes/stocktake-start-modal/stocktake-start-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window of a new stock-taking: its name and the goods to count (everything, a category, a supplier).
 * @dependencies AdminModalComponent, API shop/categories, shop/suppliers (choices), shop/stocktakes
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { Observable, catchError, finalize, of } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { PermissionService } from '../../../../../core/auth/services/permission.service';
import { Stocktake } from '../stocktakes.models';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';
import { ShopFeaturesService } from '../../shared/shop-features.service';
import { ShopWarehousesService } from '../../shared/shop-warehouses.service';
import { WarehouseSelectComponent } from '../../shared/warehouse-select/warehouse-select.component';

/** A category or a supplier of the choice. */
interface Choice { id: number; name: string; }

/**
 * @description Popup of a new stock-taking.
 * @usage <app-stocktake-start-modal (closed)="…($event)" /> - emits the id of the started one, null = given up.
 */
@Component({
  selector: 'app-stocktake-start-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, AdminModalComponent, WarehouseSelectComponent],
  templateUrl: './stocktake-start-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class StocktakeStartModalComponent implements OnInit {
  @Output() closed = new EventEmitter<number | null>();

  categories: Choice[] = [];
  suppliers: Choice[] = [];
  name = '';
  note = '';
  categoryId = '';
  supplierId = '';
  /** Counted place, null = the main warehouse. */
  warehouseId: number | null = null;
  /** Also goods that should not be in the place at all. */
  includeEmpty = false;
  includeInactive = false;
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly permissions = inject(PermissionService);
  private readonly warehouses = inject(ShopWarehousesService);
  /** Parts of the e-shop that are used. */
  readonly features = inject(ShopFeaturesService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  ngOnInit(): void {
    this.name = this.t('default_name').replace('{date}', new Date().toLocaleDateString(this.i18n.getDateLocale()));
    this.load('shop/categories', 'shop-categories-view').subscribe(items => { this.categories = items; this.cd.markForCheck(); });
    if (this.features.on('suppliers')) this.load('shop/suppliers', 'shop-suppliers-view').subscribe(items => { this.suppliers = items; this.cd.markForCheck(); });
  }

  /** @description Another place than the main one is counted. */
  get isOtherPlace(): boolean {
    return this.warehouses.places.some(place => place.id === this.warehouseId && !place.is_main);
  }

  /** @description Choices of a list; [] without its permission - everything can be counted then. */
  private load(url: string, permission: string): Observable<Choice[]> {
    if (!this.permissions.hasPermission(permission)) return of([]);
    return this.dataHandler.getCollection<Choice>(`${url}?no_pagination=true`).pipe(catchError(() => of([])), takeUntilDestroyed(this.destroyRef));
  }

  /** @description Text of the section `shop-stocktakes`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-stocktakes.${key}`);
  }

  /** @description Starts the stock-taking and hands its id over. */
  save(): void {
    if (this.saving || !this.name.trim()) return;
    this.saving = true;
    this.dataHandler.post<Stocktake>('shop/stocktakes', {
      name: this.name.trim(), note: this.note.trim() || null,
      category_id: this.categoryId ? Number(this.categoryId) : null, supplier_id: this.supplierId ? Number(this.supplierId) : null,
      include_inactive: this.includeInactive, warehouse_id: this.warehouseId, include_empty: this.includeEmpty,
    }).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: stocktake => this.closed.emit(stocktake.id),
      // The message of the refusal is shown by the data handler.
      error: () => undefined,
    });
  }
}
