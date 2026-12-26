/**
 * @file variant-attributes.component.ts
 * @path src/app/apps/shop/admin/products/variant-attributes/variant-attributes.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Attributes of a product above its variants: which ones it has and which variants to create from their values.
 * @dependencies attributes.models.ts, IconComponent
 */

import { ChangeDetectionStrategy, Component, EventEmitter, Input, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { IconComponent } from '../../../../../shared/components/icon/icon.component';
import { MAX_ATTRIBUTES, ShopAttribute, ValueChoice, combinations, sameValues } from '../../attributes/attributes.models';

/**
 * @description Choice of the attributes and the missing combinations.
 * @usage <app-variant-attributes [attributes]="all" [chosen]="ids" [variants]="variants" (toggled)="…" (created)="…" (edited)="…" />
 */
@Component({
  selector: 'app-variant-attributes',
  standalone: true,
  imports: [FormsModule, IconComponent],
  templateUrl: './variant-attributes.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', './variant-attributes.component.css'],
  changeDetection: ChangeDetectionStrategy.Default
})
export class VariantAttributesComponent {
  /** All attributes of the shop. */
  @Input({ required: true }) attributes: ShopAttribute[] = [];
  /** Ids of the ones the product has. */
  @Input({ required: true }) chosen: number[] = [];
  /** Variants of the form with their `values`. */
  @Input({ required: true }) variants: { values?: ValueChoice; _delete?: boolean }[] = [];
  /** The person may change the list of attributes. */
  @Input() canEdit = false;
  /** An attribute was ticked or unticked. */
  @Output() toggled = new EventEmitter<number>();
  /** Variants to create. */
  @Output() created = new EventEmitter<{ name: string; values: ValueChoice }[]>();
  /** The window of an attribute should open, null = a new one. */
  @Output() edited = new EventEmitter<ShopAttribute | null>();

  /** Values ticked for the new variants, by the attribute. */
  ticked: Record<number, number[]> = {};
  readonly max = MAX_ATTRIBUTES;
  readonly i18n = inject(AdminLocalizationService);

  /** @description Text of the section `shop-products`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-products.${key}`);
  }

  /** @description Attributes of the product in the order they were chosen. */
  get used(): ShopAttribute[] {
    return this.chosen.map(id => this.attributes.find(attribute => attribute.id === id)).filter((attribute): attribute is ShopAttribute => !!attribute);
  }

  /** @description Ticks / unticks a value for the new variants. */
  tick(attributeId: number, valueId: number): void {
    const values = this.ticked[attributeId] ?? [];
    this.ticked[attributeId] = values.includes(valueId) ? values.filter(id => id !== valueId) : [...values, valueId];
  }

  /** @description Combinations of the ticked values the product does not have yet. */
  get missing(): { name: string; values: ValueChoice }[] {
    const used = this.used;
    return combinations(used, this.ticked).filter(row => !this.variants.some(variant => !variant._delete && sameValues(used, variant.values, row.values)));
  }

  /** @description Hands the missing variants over; the ticks go. */
  create(): void {
    this.created.emit(this.missing);
    this.ticked = {};
  }
}
