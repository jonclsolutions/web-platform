/**
 * @file attribute-modal.component.ts
 * @path src/app/apps/shop/admin/attributes/attribute-modal/attribute-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window of an attribute: its name, its values in their order and their translations. Opened from the list and from the form of a product.
 * @dependencies AdminModalComponent, TranslationFieldsComponent, DataHandler (shop/attributes), ShopLanguagesService
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { RowButton, RowButtonLanguage, languageRowButtons } from '../../../../../admin/components/builders/row-button-builder/row-button';
import { RowButtonBuilderComponent } from '../../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../../core/services/confirm-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { PermissionService } from '../../../../../core/auth/services/permission.service';
import { IconComponent } from '../../../../../shared/components/icon/icon.component';
import { ShopLanguagesService } from '../../shared/shop-languages.service';
import { TranslationFieldsComponent } from '../../shared/translation-fields/translation-fields.component';
import { TranslatedField, missingTexts } from '../../shared/translations';
import { AttributeValue, ShopAttribute } from '../attributes.models';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';

/** What the window did: the saved attribute, `deleted`, or nothing. */
export type AttributeClosing = { saved?: ShopAttribute; deleted?: boolean };

/**
 * @description Popup of an attribute.
 * @usage <app-attribute-modal [attribute]="row" (closed)="…($event)" /> - null = a new one.
 */
@Component({
  selector: 'app-attribute-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, AdminModalComponent, IconComponent, RowButtonBuilderComponent, TranslationFieldsComponent],
  templateUrl: './attribute-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', './attribute-modal.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class AttributeModalComponent implements OnInit {
  @Input() attribute: ShopAttribute | null = null;
  @Output() closed = new EventEmitter<AttributeClosing>();

  /** Edited copy. */
  edited: { name: string; translations: ShopAttribute['translations']; values: AttributeValue[] } = { name: '', translations: {}, values: [] };
  /** Values to add, separated by commas. */
  added = '';
  languages: RowButtonLanguage[] = [];
  translationLang = '';
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly permissions = inject(PermissionService);
  private readonly cd = inject(ChangeDetectorRef);

  constructor() {
    inject(ShopLanguagesService).others$.pipe(takeUntilDestroyed()).subscribe(languages => {
      this.languages = languages;
      this.translationLang = languages[0]?.code ?? '';
      this.cd.markForCheck();
    });
  }

  ngOnInit(): void {
    if (this.attribute) this.edited = { name: this.attribute.name, translations: this.attribute.translations ?? {}, values: this.attribute.values.map(value => ({ ...value })) };
  }

  /** @description Text of the section `shop-attributes`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-attributes.${key}`);
  }

  /** @description Whether the person may save the attribute. */
  get canSave(): boolean {
    return this.permissions.hasPermission(this.attribute ? 'shop-products-update' : 'shop-products-create');
  }

  /** @description Whether the person may delete it. */
  get canDelete(): boolean {
    return !!this.attribute && this.permissions.hasPermission('shop-products-delete');
  }

  /** @description Languages of the translations with the number of the missing texts. */
  get languageTabs(): RowButton[] {
    const missing = (lang: string) => missingTexts(this.nameField(this.edited.name), this.edited.translations, lang)
      + this.edited.values.reduce((sum, value) => sum + missingTexts(this.nameField(value.name), value.translations, lang), 0);
    return languageRowButtons(this.languages, { showName: true, count: missing, inactiveTitle: this.i18n.getValue('shop-translations.inactive') });
  }

  /** @description The name as a text to translate. */
  nameField(source: string, label = this.t('label_name'), max = 50): TranslatedField[] {
    return [{ key: 'name', label, source, max }];
  }

  /** @description Adds the typed values ("S, M, L"); the ones already there are left out. */
  addValues(): void {
    const known = new Set(this.edited.values.map(value => value.name.trim().toLowerCase()));
    for (const name of this.added.split(/[,;\n]/).map(text => text.trim().slice(0, 100)).filter(Boolean)) {
      if (!known.has(name.toLowerCase())) this.edited.values.push({ name, translations: {} });
      known.add(name.toLowerCase());
    }
    this.added = '';
  }

  /** @description Moves a value up (-1) or down (1). */
  move(index: number, step: number): void {
    const [value] = this.edited.values.splice(index, 1);
    this.edited.values.splice(index + step, 0, value);
  }

  /** @description Whether the attribute can be saved. */
  get valid(): boolean {
    return !!this.edited.name.trim() && this.edited.values.every(value => value.name.trim());
  }

  /** @description Saves the attribute with all its values. */
  save(): void {
    if (this.saving) return;
    this.addValues();
    if (!this.valid) return;
    const body = { ...this.edited, name: this.edited.name.trim() };
    this.saving = true;
    (this.attribute
      ? this.dataHandler.putWithMeta<ShopAttribute>(`shop/attributes/${this.attribute.id}`, body)
      : this.dataHandler.postWithMeta<ShopAttribute>('shop/attributes', body)
    ).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: ({ data }) => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t('saved_message'), 'success');
        this.closed.emit({ saved: data! });
      },
      // The message of the refusal is shown by the data handler; the form stays.
      error: () => undefined,
    });
  }

  /** @description Deletes the attribute after a question. */
  async remove(): Promise<void> {
    if (this.saving || !this.attribute || !await this.confirm.open(this.t('delete_title'), this.t('delete_message').replace('{name}', this.attribute.name))) return;
    this.saving = true;
    this.cd.markForCheck();
    this.dataHandler.deleteWithMeta(`shop/attributes/${this.attribute.id}`).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: () => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t('deleted_message'), 'success');
        this.closed.emit({ deleted: true });
      },
      error: () => undefined,
    });
  }
}
