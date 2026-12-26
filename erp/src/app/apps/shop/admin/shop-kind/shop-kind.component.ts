/**
 * @file shop-kind.component.ts
 * @path src/app/apps/shop/admin/shop-kind/shop-kind.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Kind of the e-shop: one click for a person who sells what he makes or for a shop with suppliers, every part can be switched on and off by itself,
 *   and whether the seller is a VAT payer. The menu and the forms follow at once.
 * @dependencies DataHandler (GET / PUT shop/settings/kind), AuthService (the session with the switched-off pages), ShopCurrenciesService
 */

import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { finalize } from 'rxjs';

import { AuthService } from '../../../../core/auth/auth.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { ShopCurrenciesService } from '../shared/shop-currencies.service';

/** A part of the e-shop. */
export interface ShopFeature {
  key: string;
  on: boolean;
  /** Records that use it (products with variants, open purchase orders…). */
  uses: number;
  /** The part it cannot be without. */
  needs?: string | null;
}

/** Answer of the API (ShopSiteSettingController::showKind). */
export interface ShopKind {
  features: ShopFeature[];
  /** Ready kinds: name → parts that are on. */
  presets: Record<string, string[]>;
  vat_payer: boolean;
}

/** Headings of the list of the parts; a part that is in none of them is shown with the last one. */
const GROUPS: Record<string, string[]> = {
  goods: ['variants', 'manufacturers', 'parameters', 'downloads', 'related', 'transfers'],
  stock: ['stock', 'warehouses', 'suppliers', 'reports'],
  sale: ['coupons', 'invoices', 'reviews', 'favorites', 'cart-reminders']
};

/** Endpoint of the page. */
export const SHOP_KIND_URL = 'shop/settings/kind';

/**
 * @description Page `/admin/shop/kind`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-kind',
  standalone: true,
  imports: [FormsModule, RouterLink, PageHeaderComponent],
  templateUrl: './shop-kind.component.html',
  styleUrls: ['../../../../admin/shared-styles/modal.css', './shop-kind.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ShopKindComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly alerts = inject(AlertDialogService);
  private readonly auth = inject(AuthService);
  private readonly permissions = inject(PermissionService);
  private readonly currencies = inject(ShopCurrenciesService);
  readonly i18n = inject(AdminLocalizationService);

  /** Edited kind (null while loading). */
  readonly kind = signal<ShopKind | null>(null);
  readonly failed = signal(false);
  readonly saving = signal(false);
  /** Names of the ready kinds. */
  readonly presetNames = computed(() => Object.keys(this.kind()?.presets ?? {}));
  /** The parts under their headings. */
  readonly groups = computed(() => {
    const features = this.kind()?.features ?? [];
    const names = Object.keys(GROUPS);
    const groupOf = (key: string) => names.find(name => GROUPS[name].includes(key)) ?? names[names.length - 1];
    return names.map(name => ({ name, features: features.filter(feature => groupOf(feature.key) === name).sort((a, b) => GROUPS[name].indexOf(a.key) - GROUPS[name].indexOf(b.key)) })).filter(group => group.features.length);
  });
  /** The ready kind the chosen parts are the same as, null = a choice of one's own. */
  readonly chosenPreset = computed(() => {
    const kind = this.kind();
    if (!kind) return null;
    const on = this.partsOn(kind);
    return Object.keys(kind.presets).find(name => kind.presets[name].length === on.length && kind.presets[name].every(key => on.includes(key))) ?? null;
  });

  /** @description Loads the kind. */
  ngOnInit(): void {
    this.dataHandler.get<ShopKind>(SHOP_KIND_URL).subscribe({ next: kind => this.kind.set(kind), error: () => this.failed.set(true) });
  }

  /** @description Text of the page. */
  t(key: string): string {
    return this.i18n.getValue(`shop-kind.${key}`);
  }

  /** @description The user may save the page. */
  get canUpdate(): boolean {
    return this.permissions.hasPermission('shop-sales-settings-update');
  }

  /** @description What uses the part ("Produkty s variantami: 12"), '' = nothing. */
  usesOf(feature: ShopFeature): string {
    return feature.uses ? this.t(`uses_${feature.key}`).replace('{count}', String(feature.uses)) : '';
  }

  /** @description Chooses a ready kind; nothing is saved yet. */
  choosePreset(name: string): void {
    this.kind.update(kind => kind && { ...kind, features: kind.features.map(feature => ({ ...feature, on: kind.presets[name].includes(feature.key) })) });
  }

  /** @description Switches one part on or off; a part goes on with the one it needs and off together with it. */
  toggle(key: string): void {
    this.kind.update(kind => {
      if (!kind) return kind;
      const changed = kind.features.find(feature => feature.key === key)!;
      const on = !changed.on;
      return { ...kind, features: kind.features.map(feature => (feature.key === key || (on ? feature.key === changed.needs : feature.needs === key) ? { ...feature, on } : feature)) };
    });
  }

  /** @description Whether the seller is a VAT payer. */
  setVatPayer(payer: boolean): void {
    this.kind.update(kind => kind && { ...kind, vat_payer: payer });
  }

  /** @description Saves the kind; the menu is loaded again with the session. */
  save(): void {
    const kind = this.kind();
    if (!kind || this.saving()) return;
    this.saving.set(true);
    this.dataHandler.put<ShopKind>(SHOP_KIND_URL, { off: kind.features.filter(feature => !feature.on).map(feature => feature.key), vat_payer: kind.vat_payer })
      .pipe(finalize(() => this.saving.set(false)))
      .subscribe({
        next: saved => {
          this.kind.set(saved);
          this.currencies.reload();
          this.auth.refreshAccessToken().subscribe({ error: () => undefined }); // the menu follows on the next load at the latest
          this.alerts.open(this.i18n.getValue('shared.success'), this.t('saved_message'), 'success');
        }
      });
  }

  /** @description Keys of the parts that are on. */
  private partsOn(kind: ShopKind): string[] {
    return kind.features.filter(feature => feature.on).map(feature => feature.key);
  }
}
