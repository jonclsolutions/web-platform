/**
 * @file translation-fields.component.ts
 * @path src/app/apps/shop/admin/shared/translation-fields/translation-fields.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Texts of a record in one language with the Czech ones next to them.
 * @dependencies translations.ts, texts of the section `shop-translations`
 */

import { ChangeDetectionStrategy, Component, EventEmitter, Input, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { TranslatedField, Translations } from '../translations';

/**
 * @description Fields of the texts of one language.
 * @usage <app-translation-fields idPrefix="product" lang="en" [fields]="fields" [texts]="product.translations" (textsChange)="product.translations = $event" />
 */
@Component({
  selector: 'app-translation-fields',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './translation-fields.component.html',
  styleUrls: ['../../shared-styles/list-page.css', './translation-fields.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class TranslationFieldsComponent {
  /** Beginning of the ids of the inputs. */
  @Input({ required: true }) idPrefix = '';
  @Input({ required: true }) lang = '';
  @Input({ required: true }) fields: TranslatedField[] = [];
  @Input() texts: Translations | null | undefined = null;
  @Output() textsChange = new EventEmitter<Translations>();

  readonly i18n = inject(AdminLocalizationService);

  /** @description Text of the section `shop-translations`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-translations.${key}`);
  }

  /** @description Fields with a Czech text, or with a translation of a text that is not there any more. */
  get shown(): TranslatedField[] {
    return this.fields.filter(field => field.source?.trim() || this.valueOf(field));
  }

  /** @description Text of a field in the language. */
  valueOf(field: TranslatedField): string {
    return this.texts?.[field.key]?.[this.lang] ?? '';
  }

  /** @description Hands the changed texts over; the other languages stay. */
  change(field: TranslatedField, value: string): void {
    this.textsChange.emit({ ...(this.texts ?? {}), [field.key]: { ...(this.texts?.[field.key] ?? {}), [this.lang]: value } });
  }
}
