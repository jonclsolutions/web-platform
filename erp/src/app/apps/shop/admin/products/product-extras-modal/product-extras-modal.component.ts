/**
 * @file product-extras-modal.component.ts
 * @path src/app/apps/shop/admin/products/product-extras-modal/product-extras-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window of what a product has besides its form: parameters, files for the customers and related goods, each only when the e-shop uses it. Everything is saved at once.
 * @dependencies AdminModalComponent, GoodsPickerComponent, TranslationFieldsComponent, DataHandler (shop/products/{id}/extras)
 */

import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { Observable, finalize, map } from 'rxjs';

import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { RowButton, RowButtonItems, RowButtonLanguage, languageRowButtons } from '../../../../../admin/components/builders/row-button-builder/row-button';
import { RowButtonBuilderComponent } from '../../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';
import { PermissionService } from '../../../../../core/auth/services/permission.service';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { IconComponent } from '../../../../../shared/components/icon/icon.component';
import { saveBlob } from '../../../../../shared/utils/save-blob';
import { environment } from '../../../../../../environments/environment';
import { GoodsPickerComponent, PickedGoods } from '../../shared/goods-picker/goods-picker.component';
import { ShopFeaturesService } from '../../shared/shop-features.service';
import { ShopLanguagesService } from '../../shared/shop-languages.service';
import { TranslationFieldsComponent } from '../../shared/translation-fields/translation-fields.component';
import { TranslatedField, Translations, appendTranslations, missingTexts } from '../../shared/translations';

/** Goods offered with the product. */
export interface RelatedGoods { id: number; name: string; sku: string | null; is_active: boolean }
export interface ProductParameter { id?: number; name: string; value: string; translations?: Translations | null }
/** A stored file, or a chosen one that is sent with the save. */
export interface ProductFile { id?: number; name: string; translations?: Translations | null; type: string; size: number; file?: File }
/** Answer of the API (ProductExtras::of). */
export interface ProductExtras { related: RelatedGoods[]; parameters: ProductParameter[]; downloads: ProductFile[]; /** Fingerprint of what was opened. */ edit_version?: string }

/** The most of them and the biggest file (API ProductExtras). */
const LIMITS = { related: 12, parameters: 50, downloads: 10 };
const TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'zip'];
const MAX_MB = 20;
/** The most the server takes in one save, with a reserve for the texts. */
const MAX_SAVE_MB = 100;

/**
 * @description Popup of the parameters, files and related goods.
 * @usage <app-product-extras-modal [product]="row" (closed)="…" />
 */
@Component({
  selector: 'app-product-extras-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, AdminModalComponent, GoodsPickerComponent, IconComponent, RowButtonBuilderComponent, TranslationFieldsComponent],
  templateUrl: './product-extras-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', '../../attributes/attribute-modal/attribute-modal.component.css', './product-extras-modal.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ProductExtrasModalComponent implements OnInit {
  @Input({ required: true }) product!: { id: number; name: string };
  @Output() closed = new EventEmitter<void>();

  readonly i18n = inject(AdminLocalizationService);
  readonly features = inject(ShopFeaturesService);
  private readonly dataHandler = inject(DataHandler);
  private readonly http = inject(HttpClient);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);

  readonly canSave = inject(PermissionService).hasPermission('shop-products-update');
  readonly limits = LIMITS;
  readonly accept = TYPES.map(type => `.${type}`).join(',');
  extras: ProductExtras | null = null;
  languages: RowButtonLanguage[] = [];
  translationLang = '';
  saving = false;
  /** Why the chosen file was not taken, '' = it was. */
  fileProblem = '';
  private readonly tabs = new RowButtonItems();

  constructor() {
    inject(ShopLanguagesService).others$.pipe(takeUntilDestroyed()).subscribe(languages => {
      this.languages = languages;
      this.translationLang = languages[0]?.code ?? '';
      this.cd.markForCheck();
    });
  }

  ngOnInit(): void {
    this.dataHandler.get<ProductExtras>(this.url).subscribe({
      next: extras => { this.extras = extras; this.cd.markForCheck(); },
      // The reason is shown by the data handler.
      error: () => this.closed.emit()
    });
  }

  private get url(): string {
    return `shop/products/${this.product.id}/extras`;
  }

  /** @description Text of the window. */
  t(key: string): string {
    return this.i18n.getValue(`shop-product-extras.${key}`);
  }

  /** @description Moves a row up (-1) or down (1). */
  move<T>(rows: T[], index: number, step: number): void {
    const [row] = rows.splice(index, 1);
    rows.splice(index + step, 0, row);
  }

  /** @description A new empty parameter. */
  addParameter(): void {
    this.extras?.parameters.push({ name: '', value: '', translations: {} });
  }

  /** @description Goods of the picker for a typed text, without the product itself and the chosen ones. */
  readonly searchGoods = (text: string): Observable<(PickedGoods & { goods: RelatedGoods })[]> =>
    this.dataHandler.getInBackground<RelatedGoods[]>(`shop/products?per_page=20&search=${encodeURIComponent(text)}`).pipe(map(products => products
      .filter(goods => goods.id !== this.product.id && !this.extras?.related.some(one => one.id === goods.id))
      .map(goods => ({ goods, label: this.labelOf(goods), note: goods.is_active ? undefined : this.t('not_on_sale') }))));

  /** @description Name of goods with the code. */
  labelOf(goods: RelatedGoods): string {
    return goods.name + (goods.sku ? ` (${goods.sku})` : '');
  }

  /** @description Adds the chosen goods. */
  relate(picked: { goods: RelatedGoods }): void {
    this.extras?.related.push(picked.goods);
  }

  /** @description Takes a file to be sent with the save; its name becomes the text of the link. */
  addFile(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = ''; // the same file can be chosen again
    if (!file || !this.extras) return;
    const type = file.name.split('.').pop()!.toLowerCase();
    const total = this.extras.downloads.reduce((sum, row) => sum + (row.file?.size ?? 0), file.size);
    this.fileProblem = !TYPES.includes(type) ? this.t('file_type') : file.size > MAX_MB * 1024 * 1024 ? this.t('file_size') : total > MAX_SAVE_MB * 1024 * 1024 ? this.t('file_total') : '';
    if (!this.fileProblem) this.extras.downloads.push({ name: file.name.replace(/\.[^.]*$/, '').slice(0, 150), translations: {}, type, size: file.size, file });
  }

  /** @description Size of a file for people. */
  size(bytes: number): string {
    const [value, unit] = bytes >= 1048576 ? [bytes / 1048576, 'MB'] : [Math.max(bytes / 1024, 0.1), 'kB'];
    return `${new Intl.NumberFormat(this.i18n.getDateLocale(), { maximumFractionDigits: value < 10 ? 1 : 0 }).format(value)} ${unit}`;
  }

  /** @description Saves a stored file to the computer. */
  download(file: ProductFile): void {
    this.http.get(`${environment.base_api_url}/shop/products/${this.product.id}/files/${file.id}`, { responseType: 'blob' }).subscribe({
      next: blob => saveBlob(blob, `${file.name}.${file.type}`),
      error: () => this.alert.open(this.i18n.getValue('shared.error'), this.t('download_failed'), 'danger')
    });
  }

  /** @description Texts of the rows to translate. */
  get translated(): { row: ProductParameter | ProductFile; id: string; fields: TranslatedField[] }[] {
    const { parameters = [], downloads = [] } = this.extras ?? {};
    return [
      ...(this.features.on('parameters') ? parameters : []).map((row, i) => ({ row, id: `extra-parameter-${i}`, fields: [
        { key: 'name', label: this.t('label_name'), source: row.name, max: 100 }, { key: 'value', label: this.t('label_value'), source: row.value, max: 500 }] })),
      ...(this.features.on('downloads') ? downloads : []).map((row, i) => ({ row, id: `extra-file-${i}`, fields: [{ key: 'name', label: this.t('label_file_name'), source: row.name, max: 150 }] }))
    ].filter(item => item.fields.some(field => field.source.trim()));
  }

  /** @description Languages with the number of the missing texts. */
  get languageTabs(): RowButton[] {
    const missing = (lang: string) => this.translated.reduce((sum, item) => sum + missingTexts(item.fields, item.row.translations, lang), 0);
    return this.tabs.update(languageRowButtons(this.languages, { showName: true, count: missing, inactiveTitle: this.i18n.getValue('shop-translations.inactive') }));
  }

  /** @description Whether every row is filled in. */
  get valid(): boolean {
    return !!this.extras && this.extras.parameters.every(row => row.name.trim() && row.value.trim()) && this.extras.downloads.every(row => row.name.trim());
  }

  /** @description Sends everything with the new files. */
  save(): void {
    if (!this.extras || !this.valid || this.saving) return;
    const body = new FormData();
    body.append('_method', 'PUT');
    if (this.extras.edit_version) body.append('edit_version', this.extras.edit_version);
    if (this.features.on('related')) this.extras.related.forEach((goods, i) => body.append(`related[${i}]`, String(goods.id)));
    const append = (part: string, row: ProductParameter | ProductFile, i: number) => {
      if (row.id) body.append(`${part}[${i}][id]`, String(row.id));
      body.append(`${part}[${i}][name]`, row.name.trim());
      appendTranslations(body, `${part}[${i}][translations]`, row.translations);
    };
    if (this.features.on('parameters')) this.extras.parameters.forEach((row, i) => { append('parameters', row, i); body.append(`parameters[${i}][value]`, row.value.trim()); });
    if (this.features.on('downloads')) this.extras.downloads.forEach((row, i) => { append('downloads', row, i); if (row.file) body.append(`downloads[${i}][file]`, row.file); });
    this.saving = true;
    this.dataHandler.uploadPut<ProductExtras>(this.url, body).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: () => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t('saved_message'), 'success');
        this.closed.emit();
      },
      // The message of the refusal is shown by the data handler; the form stays.
      error: () => undefined
    });
  }
}
