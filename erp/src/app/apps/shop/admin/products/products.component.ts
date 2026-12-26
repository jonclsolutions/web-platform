/**
 * @file products.component.ts
 * @path src/app/apps/shop/admin/products/products.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Central management component for store inventory, handling CRUD operations for products, variants, and product imagery.
 * @note Clickable rows (2026-11): a row opens the own form of the product (edit permission) or its
 *   detail, with the actions of the product (Variants, Images, Delete) left in the footer;
 *   `?record=ID` in the address (BaseDataComponent record popup).
 * @dependencies
 * - BaseDataComponent: Provides base CRUD functionality.
 * - ConfirmDialogService: Facilitates user confirmation for deletion actions.
 * - ResourceCacheService: TTL cache of the lookup data (categories, suppliers, manufacturers), 5 min.
 * - Config.create* factory functions: i18n-aware definitions.
 * - AdminModalComponent: the frame of the product popups (detail, form, variants, variant images, images).
 * @note Product and variant images: JPG / PNG / WebP up to 5 MB, checked when the file is chosen; a larger one is
 *   shrunk in the browser when the user agrees (ImageFilesService).
 */

import { Component, ChangeDetectionStrategy, OnInit, OnDestroy, inject } from '@angular/core';
import { combineLatest } from 'rxjs';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { formState, mayDiscard } from '../shared/unsaved';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';
import { MANUFACTURERS_CACHE_KEY } from '../manufacturers/manufacturers.config';
import { Variant, ProductImage, ProductPrices, Category, Supplier, Product } from './';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { RowButton, RowButtonLanguage, languageRowButtons } from '../../../../admin/components/builders/row-button-builder/row-button';
import { TableButtons } from '../../../../shared/interfaces/table-buttons';
import { RowButtonBuilderComponent } from '../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { GraphBuilderComponent } from '../../../../admin/components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../../shared/interfaces/graph-format';
import { ProductExtrasModalComponent } from './product-extras-modal/product-extras-modal.component';
import { ProductTransferModalComponent } from './product-transfer-modal/product-transfer-modal.component';
import * as Config from './products.config';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { RecordActionsComponent } from '../../../../admin/components/record-actions/record-actions.component';
import { AdminDatePipe } from '../../../../admin/shared-date/admin-date.pipe';
import { RecordAuthorshipComponent } from '../../../../admin/components/record-history/record-authorship.component';
import { HistoryFieldsMemo } from '../../../../admin/components/record-history/record-history';
import { ShopCurrenciesService } from '../shared/shop-currencies.service';
import { IMAGE_FILE_TYPES, ImageFilesService } from '../../../../core/services/image-files.service';
import { ShopFeaturesService } from '../shared/shop-features.service';
import { ShopWarehousesService, Warehouse } from '../shared/shop-warehouses.service';
import { AdminIconComponent } from '../../../../admin/components/admin-icon/admin-icon.component';
import { IconComponent } from '../../../../shared/components/icon/icon.component';
import { ShopLanguagesService } from '../shared/shop-languages.service';
import { TranslationFieldsComponent } from '../shared/translation-fields/translation-fields.component';
import { TranslatedField, appendTranslations, missingTexts } from '../shared/translations';
import { AttributeClosing, AttributeModalComponent } from '../attributes/attribute-modal/attribute-modal.component';
import { ATTRIBUTES_CACHE_KEY, MAX_ATTRIBUTES, ShopAttribute, ValueChoice } from '../attributes/attributes.models';
import { VariantAttributesComponent } from './variant-attributes/variant-attributes.component';
import { isValidEan } from '../shared/scan';

/** Pieces at which a new product is reported as low stock - 0 would report it only when sold out. */
const DEFAULT_WARNING_LEVEL = 10;

/** A value of an attribute a variant has. */
interface VariantOption { value_id: number; attribute_id: number; }

/** Part of the form of a product. */
type ProductTab = 'basic' | 'variants' | 'images' | 'translations';

@Component({
  selector: 'app-products',
  standalone: true,
  imports: [AdminDatePipe, CommonModule, FormsModule, SHARED_UI_BUILDERS, ActionMenuBuilderComponent, GraphBuilderComponent, PageHeaderComponent, AdminModalComponent, RecordActionsComponent, RecordAuthorshipComponent, AdminIconComponent, IconComponent, RowButtonBuilderComponent, TranslationFieldsComponent, VariantAttributesComponent, AttributeModalComponent, ProductTransferModalComponent, ProductExtrasModalComponent],
  templateUrl: './products.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css', '../shared-styles/list-page.css', '../../../../admin/shared-styles/modal.css', './products.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ProductsComponent extends BaseDataComponent<Product> implements OnInit, OnDestroy {
  /** `accept` of the image inputs - only the types the API takes. */
  readonly imageAccept = IMAGE_FILE_TYPES.join(',');
  /** Check and shrinking of the chosen image files; saving waits while it is busy. */
  readonly imageFiles = inject(ImageFilesService);

  /** Labels / choices of the fields for the history of a product (issue #82). */
  readonly historyFields = new HistoryFieldsMemo();

  override apiEndpoint: string = 'shop/products';

  protected override translationSection: string = 'shop-products';

  /** List presets of the links: `low_stock` = the calendar, `without_safety_data` and `untranslated` = the notifications - see BaseDataComponent.linkPresets. */

  protected override readonly linkPresets = ['low_stock', 'without_safety_data', 'variant_price_missing', 'untranslated', 'stranded_stock'];

  /** Parts of the e-shop that are used (E-shop → Kind of the e-shop). */
  readonly features = inject(ShopFeaturesService);
  /** The prices are with VAT. */
  vatPayer = true;
  private readonly warehouses = inject(ShopWarehousesService);

  /** @description Warehouses the goods may lie in, [] = one only. */
  get places(): Warehouse[] {
    return this.warehouses.places;
  }

  /** @description What a changed number of pieces does, by the places the account works with. */
  get stockHint(): string {
    if (!this.places.length) return this.t('hint_stock_change');
    const mine = this.warehouses.mine;
    return mine.length && mine.length < this.places.length ? this.t('hint_stock_mine').replace('{place}', mine[0].name) : this.t('hint_stock_places');
  }

  /** @description Text of the page; of a seller who is no VAT payer the one without "with VAT" when there is one (`<key>_no_vat`). */
  public override t(key: string): string {
    return (this.vatPayer ? null : this.i18n.findValue(`shop-products.${key}_no_vat`)) ?? this.i18n.getValue(`shop-products.${key}`);
  }

  tableCaption: string = '';

  private resourceCache = inject(ResourceCacheService);
  private readonly CATEGORIES_CACHE_KEY = 'shop-products:categories';
  private readonly SUPPLIERS_CACHE_KEY = 'shop-products:suppliers';
  private readonly LOOKUP_TTL_MS = 5 * 60 * 1000;

  categories: Category[] = [];
  suppliers: Supplier[] = [];
  /** Manufacturers to choose from (safety data). */
  manufacturers: Supplier[] = [];

  showProductForm   = false;
  /** Shown part of the form of a product. */
  formTab: ProductTab = 'basic';
  /** Languages of the shop besides Czech and the one being translated. */
  languages: RowButtonLanguage[] = [];
  translationLang = '';
  /** The product is being saved - the button waits, so a double click does not save it twice. */
  saving            = false;
  showDetailsModal  = false;
  showFiltersPanel  = false;

  selectedProductForDetail: any   = null;
  selectedProduct: Product | null = null;
  editingProduct: any             = null;
  editingVariantIdx: number | null = null;
  editingVariantImages: ProductImage[] = [];

  private isProcessing = false;

  productColumns: Core.ColumnDefinition[]  = [];
  trashProductColumns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[]           = [];

  /** Cache of `visibleToolbarButtons` (stable array for the OnPush action menu). */
  private visibleToolbarCache: { source: Core.Button[]; trash: boolean; buttons: Core.Button[] } | null = null;

  /**
   * @description Toolbar of the page as shown: adding a record is hidden while the trash is
   *   shown (like on the other list pages) - the visible "+ Přidat" button follows it.
   */
  get visibleToolbarButtons(): Core.Button[] {
    const cache = this.visibleToolbarCache;
    if (cache?.source === this.toolbarButtons && cache.trash === this.showTrashTable) return cache.buttons;
    const buttons = this.toolbarButtons.map(btn =>
      btn.action === 'handleCreateFormOpened' && this.showTrashTable ? { ...btn, showIf: false } : btn);
    this.visibleToolbarCache = { source: this.toolbarButtons, trash: this.showTrashTable, buttons };
    return buttons;
  }
  override formFields: any[]      = [];
  selectedFormCategories: Category[] = [];

  graphColumns: GraphColumnOption[] = [];

  /** The window with the import and export of the goods is open. */
  showTransfer = false;
  /** Product whose parameters, files and related goods are open. */
  extrasOf: { id: number; name: string } | null = null;

  /** Shown currencies that need a price of their own. */
  currencies: string[] = [];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router,
    private confirmDialog: ConfirmDialogService
  ) {
    super(dataHandler, cd, genericTableService);

    inject(ShopCurrenciesService).others$.pipe(takeUntilDestroyed()).subscribe(currencies => { this.currencies = currencies; this.cd.markForCheck(); });
    inject(ShopLanguagesService).others$.pipe(takeUntilDestroyed()).subscribe(languages => { this.languages = languages; this.translationLang = languages[0]?.code ?? ''; this.cd.markForCheck(); });
    const vatPayer$ = inject(ShopCurrenciesService).vatPayer$;
    combineLatest([this.i18n.translations$, vatPayer$, this.warehouses.places$]).pipe(takeUntilDestroyed()).subscribe(([, vatPayer]) => {
      this.vatPayer = vatPayer;
      this.tableCaption = this.t('table_header');
      this.toolbarButtons = Config.createToolbarButtons(this.i18n).map(btn =>
        (btn.permission && !this.permissionService.hasPermission(btn.permission)) || (btn.action === 'openTransfer' && !this.features.on('transfers')) ? { ...btn, showIf: false } : btn);
      this.buttons = Config.createProductButtons(this.i18n).filter(button => (button.action !== 'custom_prod_var' || this.features.on('attributes'))
        && (button.action !== 'custom_prod_extras' || (['parameters', 'downloads', 'related'] as const).some(part => this.features.on(part))));
      this.productColumns = Config.createProductColumns(this.i18n);
      this.trashProductColumns = Config.createTrashProductColumns(this.i18n);
      this.filterColumns = Config.createFilterColumns(this.i18n)
        .filter(filter => (filter.key !== 'supplier_id' || this.features.on('suppliers')) && (filter.key !== 'manufacturer_id' || this.features.on('manufacturers')));
      this.formFields = Config.createProductFormFields(this.i18n).filter(field => field.column_name !== 'supplier_id' || this.features.on('suppliers'));
      this.detailsColumns = Config.createProductDetailsColumns(this.i18n).filter(column => column.key !== 'supplier_name' || this.features.on('suppliers'));
      // "Price EUR (with VAT)" of a seller who charges none
      const price = { field: this.formFields.find(field => field.column_name === 'price_eur'), detail: this.detailsColumns.find(column => column.key === 'price_eur') };
      if (price.field) price.field.label = this.t('field_price_label');
      if (price.detail) price.detail.displayName = this.t('details_price');
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.formFields, this.filterColumns);
      // category_id / supplier_id options are dynamic data (not i18n text) -
      // they must be filled in again after every rebuild of formFields / filterColumns.
      this.updateFormFieldsOptions();
      this.cd.markForCheck();
    });
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    this.loadCategories();
    if (this.features.on('suppliers')) this.loadSuppliers();
    if (this.features.on('manufacturers')) this.loadManufacturers();
    if (this.features.on('attributes')) this.loadAttributes();
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  /**
   * @description Derives the table columns price_eur / category_name / supplier_name from the
   *   nested API data of a product row.
   */
  protected override mapListRow(product: Product): Product {
    const row: any = { ...product };
    row.price_eur     = row.prices?.price_eur_with_vat ?? 0;
    row.category_name = row.category?.name ?? '-';
    row.supplier_name = row.supplier?.name ?? '-';
    return row;
  }

  override handleToolbarAction(action: string): void {
    if (this.isProcessing) return;
    const actions: Record<string, () => void> = {
      toggleFilters:          () => this.toggleFilters(),
      handleCreateFormOpened: () => this.handleCreateFormOpened(),
      toggleTrash:            () => this.toggleTrash(),
      openGraphBuilder: () => this.openGraphBuilder(),
      exportActiveTable:      () => this.exportActiveTable(),
      openTransfer:           () => { this.showTransfer = true; this.cd.markForCheck(); },
    };
    actions[action]?.();
  }

  override exportActiveTable(): void {
    if (this.activeTable) this.activeTable.exportToCSV();
    else console.error('Active table not found for export.');
  }

  override toggleFilters(): void {
    this.showFiltersPanel = !this.showFiltersPanel;
    this.cd.markForCheck();
  }

  toggleTrash(): void {
    this.showTrashTable = !this.showTrashTable;
    if (this.showTrashTable) this.forceFullRefresh({ ...this.filters, only_trashed: 'true' });
    else                     this.refreshData();
    this.cd.markForCheck();
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }


  private loadCategories(): void {
    this.resourceCache.get(
      this.CATEGORIES_CACHE_KEY,
      () => this.dataHandler.getCollection<Category>('shop/categories?no_pagination=true'),
      this.LOOKUP_TTL_MS
    )
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => { this.categories = data; this.updateFormFieldsOptions(); this.cd.markForCheck(); },
        error: (err) => console.error('Error loading categories:', err)
      });
  }

  private loadSuppliers(): void {
    this.resourceCache.get(
      this.SUPPLIERS_CACHE_KEY,
      () => this.dataHandler.getCollection<Supplier>('shop/suppliers?no_pagination=true'),
      this.LOOKUP_TTL_MS
    )
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => { this.suppliers = data; this.updateFormFieldsOptions(); this.cd.markForCheck(); },
        error: (err) => console.error('Error loading suppliers:', err)
      });
  }

  /** @description Manufacturers of the form and of the filter. */
  private loadManufacturers(): void {
    this.resourceCache.get(
      MANUFACTURERS_CACHE_KEY,
      () => this.dataHandler.getCollection<Supplier>('shop/manufacturers?no_pagination=true'),
      this.LOOKUP_TTL_MS
    )
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => { this.manufacturers = data; this.updateFormFieldsOptions(); this.cd.markForCheck(); },
        error: (err) => console.error('Error loading manufacturers:', err)
      });
  }

  private updateFormFieldsOptions(): void {
    this.formFields.forEach(field => {
      if (field.column_name === 'category_id')
        field.options = this.categories.map(c => ({ value: c.id, label: c.name }));
      if (field.column_name === 'supplier_id')
        field.options = this.suppliers.map(s => ({ value: s.id, label: s.name }));
    });
    this.filterColumns.forEach(filter => {
      if (filter.key === 'category_id')
        filter.options = this.categories.map(c => ({ value: c.id, label: c.name }));
      if (filter.key === 'supplier_id')
        filter.options = this.suppliers.map(s => ({ value: s.id, label: s.name }));
      if (filter.key === 'manufacturer_id')
        filter.options = this.manufacturers.map(m => ({ value: m.id, label: m.name }));
    });
  }

  override handleViewDetails(item: any): void {
    if (this.isProcessing || !item.id) return;
    this.isProcessing = true;
    this.loadingService.show();

    this.getItemDetails(item.id).pipe(
      Core.finalize(() => { this.loadingService.hide(); this.isProcessing = false; this.cd.markForCheck(); }),
      Core.takeUntil(this.destroy$)
    ).subscribe({
      next: (fullProduct: any) => {
        fullProduct.price_eur     = fullProduct.prices?.price_eur_with_vat ?? 0;
        fullProduct.cost_price_eur = fullProduct.prices?.cost_price_eur    ?? 0;
        fullProduct.category_name  = fullProduct.category?.name ?? '-';
        fullProduct.supplier_name  = fullProduct.supplier?.name ?? '-';

        if (fullProduct.variants) {
          fullProduct.variants = fullProduct.variants.map((v: any) => ({
            ...v,
            vat_rate:            v.prices?.vat_rate            ?? v.vat_rate            ?? 21,
            price_with_vat_eur:  v.prices?.price_eur_with_vat  ?? v.price_with_vat_eur  ?? 0,
            price_without_vat_eur: v.prices?.price_eur_without_vat ?? v.price_without_vat_eur ?? 0,
          }));
        }

        this.selectedProductForDetail = fullProduct;
        this.showDetailsModal = true;
        this.cd.markForCheck();
      }
    });
  }

  /**
   * @description Filled in prices of a product or a variant in the other currencies ("299 Kč · 49 zł"), '' = none.
   * @param prices Prices of the API.
   */
  otherPrices(prices: { currency_prices?: Record<string, number> } | null | undefined): string {
    return Object.entries(prices?.currency_prices ?? {}).map(([currency, price]) => this.formatCurrency(Number(price), currency)).join(' · ');
  }

  /** @description Sale prices of a product or a variant for the form. */
  private saleFields(prices: ProductPrices | null | undefined): { sale_price_eur: number | null; sale_currency_prices: Record<string, any> } {
    return { sale_price_eur: prices?.sale_price_eur ?? null, sale_currency_prices: { ...(prices?.sale_currency_prices ?? {}) } };
  }

  /**
   * @description What the customer learns about the stored sale: the discount counts from the lowest price of the 30 days before it
   *   (Section 12a of the Czech Act No. 634/1992 Coll.), or none is announced and why.
   * @param row Product or variant; '' without a sale or while its price is being changed.
   */
  saleNote(row: { prices?: ProductPrices; sale_price_eur?: number | null }): string {
    const price = Number(row.prices?.sale_price_eur ?? 0);
    if (!price || (row.sale_price_eur !== undefined && Number(row.sale_price_eur) !== price)) return '';
    const reference = Number(row.prices?.sale_reference?.['EUR'] ?? 0);
    if (!reference) return this.t('sale_no_reference');
    const percent = Math.floor(+((reference - price) / reference * 100).toFixed(6));
    return this.t(percent < 1 ? 'sale_not_lower' : 'sale_shown').replace('{percent}', String(percent)).replace('{price}', this.formatCurrency(reference, 'EUR'));
  }

  /** @description Days of a stored sale (" · 1. 2. 2027 to 5. 2. 2027"), '' = not limited. */
  saleDays(prices: ProductPrices | undefined): string {
    if (!prices?.sale_from && !prices?.sale_to) return '';
    const day = (value?: string | null) => value ? new Date(`${value}T12:00:00`).toLocaleDateString(this.i18n.getDateLocale()) : '…';
    return ` · ${this.t('sale_days').replace('{from}', day(prices.sale_from)).replace('{to}', day(prices.sale_to))}`;
  }

  closeDetailsModal(): void {
    this.showDetailsModal = false;
    this.selectedProductForDetail = null;
    this.cd.markForCheck();
  }

  /**
   * @description Copy of a loaded product for the forms: prices of the product and of its variants as
   *   plain fields (the VAT rate too - the form must save the stored one, not the default), and the
   *   stock each of them had when it was loaded (`stock_loaded`) - only the difference is saved.
   * @param source Product of the API.
   * @returns Editable copy.
   */
  private editable(source: any): any {
    const product = { ...source };
    product.price_eur      = source.prices?.price_eur_with_vat ?? source.price_eur ?? 0;
    product.cost_price_eur = source.prices?.cost_price_eur     ?? 0;
    product.vat_rate       = Number(source.prices?.vat_rate ?? 21);
    product.stock_loaded   = source.stock_quantity ?? 0;
    product.currency_prices = { ...(source.prices?.currency_prices ?? {}) };
    Object.assign(product, this.saleFields(source.prices));
    // The days of the sale are shared by the product and its variants.
    const dated = [source.prices, ...(source.variants ?? []).map((v: any) => v.prices)].find(prices => prices?.sale_from || prices?.sale_to);
    product.sale_from = dated?.sale_from ?? '';
    product.sale_to = dated?.sale_to ?? '';
    if (source.variants) {
      product.variants = source.variants.map((v: any) => ({
        ...v,
        vat_rate:              Number(v.prices?.vat_rate       ?? v.vat_rate              ?? 21),
        price_with_vat_eur:    v.prices?.price_eur_with_vat    ?? v.price_with_vat_eur    ?? 0,
        price_without_vat_eur: v.prices?.price_eur_without_vat ?? v.price_without_vat_eur ?? 0,
        cost_price_eur:        v.prices?.cost_price_eur        ?? 0,
        stock_loaded:          v.stock_quantity                ?? 0,
        currency_prices:       { ...(v.prices?.currency_prices ?? {}) },
        ...this.saleFields(v.prices),
        values: Object.fromEntries((v.options ?? []).map((option: VariantOption) => [option.attribute_id, option.value_id])),
      }));
    }
    // Attributes of the product: the ones its variants have, in the order of the first variant with them.
    product.attribute_ids = [...new Set((source.variants ?? []).flatMap((v: any) => (v.options ?? []).map((option: VariantOption) => option.attribute_id)))].slice(0, MAX_ATTRIBUTES);
    return product;
  }

  /**
   * @description Pieces added to (or taken from) the stock in a form since it was loaded. The API gets
   *   this difference, so pieces sold meanwhile are not returned.
   * @param row Edited product or variant.
   */
  private stockChange(row: { stock_quantity?: number | null; stock_loaded?: number }): number {
    return Math.trunc(Number(row.stock_quantity ?? row.stock_loaded ?? 0)) - (row.stock_loaded ?? 0);
  }

  /**
   * @description Loads the product and opens its form.
   * @param product Row of the table.
   * @param event Click (does not open the row as well).
   * @param tab Part of the form shown first.
   */
  openEditProductForm(product: Product, event?: Event, tab: ProductTab = 'basic'): void {
    if (event) event.stopPropagation();
    if (this.isProcessing || !product.id) return;
    this.isProcessing = true;
    this.selectedProduct = product;
    this.loadingService.show();

    this.getItemDetails(product.id).pipe(
      Core.finalize(() => { this.loadingService.hide(); this.isProcessing = false; this.cd.markForCheck(); }),
      Core.takeUntil(this.destroy$)
    ).subscribe({
      next: (fullProduct: any) => {
        this.editingProduct = this.editable(fullProduct);
        this.selectedFormCategories = [...(fullProduct.categories ?? [])];
        this.updateFormFieldsOptions();
        this.formTab = tab;
        this.showProductForm = true;
        this.openedState = this.productState();
        this.cd.markForCheck();
      },
      error: (err) => console.error('Error loading a product:', err)
    });
  }

  /** @description The form of the product on its variants. */
  openVariantsModal(product: Product, event?: Event): void {
    this.openEditProductForm(product, event, 'variants');
  }

  /** @description The form of the product on its images. */
  openImagesModal(product: Product, event?: Event): void {
    this.openEditProductForm(product, event, 'images');
  }

  /** @description Parts of the form with the number of variants and images. */
  get formTabs(): RowButton[] {
    return [
      { value: 'basic', label: this.t('tab_basic') },
      { value: 'variants', label: this.t('section_variants'), count: this.getVisibleVariants(this.editingProduct).length || null, hidden: !this.features.on('attributes') },
      { value: 'images', label: this.t('btn_images'), count: this.getVisibleImages(this.editingProduct).length || null },
      { value: 'translations', label: this.i18n.getValue('shop-translations.tab'), hidden: !this.languages.length },
    ];
  }

  /** @description Languages of the translations; the number says how many texts of the product are missing. */
  get languageTabs(): RowButton[] {
    return languageRowButtons(this.languages, { showName: true, count: code => missingTexts(this.translatedFields, this.editingProduct?.translations, code), inactiveTitle: this.i18n.getValue('shop-translations.inactive') });
  }

  /** @description Whether the person sees and changes the purchase prices. */
  get seesCosts(): boolean {
    return this.permissionService.hasPermission('shop-costs-view');
  }

  /** @description Texts of the product that can be translated (ShopProduct::TRANSLATED of the API). */
  get translatedFields(): TranslatedField[] {
    const product = this.editingProduct;
    return [
      { key: 'name', label: this.i18n.getValue('shop-translations.name'), source: product?.name, max: 200 },
      { key: 'short_description', label: this.t('label_short_description'), source: product?.short_description, max: 500 },
      { key: 'description', label: this.t('label_full_description'), source: product?.description, max: 20000, multiline: true },
      { key: 'safety_info', label: this.t('label_safety_info'), source: product?.safety_info, max: 2000, multiline: true },
    ];
  }

  /** @description Texts of a variant that can be translated. */
  variantFields(variant: any): TranslatedField[] {
    return [
      { key: 'variant_name', label: this.i18n.getValue('shop-translations.name'), source: variant.variant_name, max: 100 },
    ];
  }

  /**
   * @description Another part of the form; nothing entered is lost.
   * @param tab Its name.
   */
  showTab(tab: string): void {
    this.formTab = tab as ProductTab;
    this.cd.markForCheck();
  }

  /**
   * @description A deleted variant back to the product (at once, the rest of the form stays as it is).
   * @param variant Deleted variant {id, variant_name}.
   */
  restoreVariant(variant: { id: number }): void {
    const product = this.editingProduct;
    this.dataHandler.post<any>(`${this.apiEndpoint}/${product.id}/variants/${variant.id}/restore`, {}).subscribe({
      next: restored => {
        product.variants = [...(product.variants ?? []), this.editable({ variants: [restored] }).variants[0]];
        product.deleted_variants = product.deleted_variants.filter((v: { id: number }) => v.id !== variant.id);
        if (!this.tellRemovedCodes(restored)) this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('variant_restored_message'), 'success');
        this.cd.markForCheck();
      },
      error: (err) => console.error('Error restoring a variant:', err)
    });
  }

  /**
   * @description Restored goods whose EAN other goods have got meanwhile come back without it - says which codes.
   * @param restored Restored product or variant.
   * @returns Whether there was something to say.
   */
  private tellRemovedCodes(restored: { ean_removed?: string[] } | null | undefined): boolean {
    if (!restored?.ean_removed?.length) return false;
    this.alertDialogService.open(this.t('ean_removed_title'), this.t('ean_removed_message').replace('{codes}', restored.ean_removed.join(', ')), 'warning');
    return true;
  }

  /** @description A product came back from the trash. */
  productRestored(product: unknown): void {
    this.tellRemovedCodes(product as { ean_removed?: string[] } | null);
    this.refreshData();
  }

  /** Attributes of the variants to choose from. */
  attributes: ShopAttribute[] = [];
  /** Attribute whose window is open, `new` = a new one. */
  editedAttribute: ShopAttribute | 'new' | null = null;

  /** @description Loads the attributes of the variants. */
  private loadAttributes(): void {
    this.resourceCache.get(
      ATTRIBUTES_CACHE_KEY,
      () => this.dataHandler.getCollection<ShopAttribute>('shop/attributes?no_pagination=true'),
      this.LOOKUP_TTL_MS
    )
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => { this.attributes = data; this.cd.markForCheck(); },
        error: (err) => console.error('Error loading attributes:', err)
      });
  }

  /** @description Attributes the edited product has. */
  get productAttributes(): ShopAttribute[] {
    return ((this.editingProduct?.attribute_ids ?? []) as number[]).map(id => this.attributes.find(attribute => attribute.id === id)).filter((attribute): attribute is ShopAttribute => !!attribute);
  }

  /** @description Whether the person may add to the list of attributes. */
  get canCreateAttributes(): boolean {
    return this.permissionService.hasPermission('shop-products-create') && this.permissionService.hasPermission('shop-products-update');
  }

  /** @description Adds an attribute to the product, or takes it away - after a question when some variant has a value of it. */
  async toggleAttribute(id: number): Promise<void> {
    const product = this.editingProduct;
    const ids: number[] = product.attribute_ids;
    if (!ids.includes(id)) {
      if (ids.length < MAX_ATTRIBUTES) product.attribute_ids = [...ids, id];
    } else {
      const used = (product.variants ?? []).filter((variant: any) => !variant._delete && variant.values?.[id]);
      const name = this.attributes.find(attribute => attribute.id === id)?.name ?? '';
      if (used.length && !(await this.confirmDialog.open(this.t('remove_attribute_title'), this.t('remove_attribute_message').replace('{name}', name).replace('{count}', String(used.length))))) return;
      product.attribute_ids = ids.filter(other => other !== id);
      (product.variants ?? []).forEach((variant: any) => { if (variant.values) delete variant.values[id]; });
    }
    this.cd.markForCheck();
  }

  /** @description New variants from the combinations of values, with the price of the product. */
  createVariants(rows: { name: string; values: ValueChoice }[]): void {
    const product = this.editingProduct;
    for (const row of rows) {
      this.addVariant();
      const variant = product.variants.at(-1);
      Object.assign(variant, { variant_name: row.name.slice(0, 100), values: { ...row.values }, price_with_vat_eur: Number(product.price_eur) || 0, currency_prices: { ...(product.currency_prices ?? {}) } });
      this.calcVariantPricesWithoutVat(variant);
    }
    this.cd.markForCheck();
  }

  /** @description Opens the window of an attribute above the form, null = a new one. */
  openAttribute(attribute: ShopAttribute | null): void {
    this.editedAttribute = attribute ?? 'new';
    this.cd.markForCheck();
  }

  /** @description A changed attribute is offered at once; a new one goes to the product. */
  attributeClosed(closing: AttributeClosing): void {
    const before = this.editedAttribute;
    this.editedAttribute = null;
    if (closing.saved || closing.deleted) {
      const id = before && before !== 'new' ? before.id : null;
      this.attributes = closing.saved
        ? (id ? this.attributes.map(attribute => (attribute.id === id ? closing.saved! : attribute)) : [...this.attributes, closing.saved])
        : this.attributes.filter(attribute => attribute.id !== id);
      if (closing.saved && !id && this.editingProduct?.attribute_ids?.length < MAX_ATTRIBUTES) this.editingProduct.attribute_ids = [...this.editingProduct.attribute_ids, closing.saved.id];
      if (closing.deleted && this.editingProduct) this.editingProduct.attribute_ids = this.editingProduct.attribute_ids.filter((other: number) => other !== id);
      this.resourceCache.invalidate(ATTRIBUTES_CACHE_KEY);
    }
    this.cd.markForCheck();
  }

  /** @description Values of a variant in the order of the attributes; nothing when the list could not be loaded, so the stored ones stay. */
  private appendValues(fd: FormData, name: string, values: ValueChoice | undefined): void {
    const known: number[] = this.editingProduct.attribute_ids ?? [];
    if (known.some(id => !this.attributes.some(attribute => attribute.id === id))) return;
    const ids = known.map(id => values?.[id]).filter(Boolean);
    if (!ids.length) fd.append(name, '');
    ids.forEach(id => fd.append(`${name}[]`, String(id)));
  }

  addVariant(): void {
    if (!this.editingProduct) return;
    this.editingProduct.variants ??= [];
    // The first variant takes the pieces of the product, the admin divides them.
    const pieces = this.isSplit && !this.hasVariants(this.editingProduct) ? this.ownPieces : 0;
    this.editingProduct.variants.push({
      variant_name: '', values: {}, sku_variant: '',
      price_with_vat_eur: 0, price_without_vat_eur: 0, currency_prices: {}, sale_currency_prices: {},
      vat_rate: this.editingProduct.vat_rate ?? 21, stock_quantity: pieces, images: []
    });
    this.cd.markForCheck();
  }

  async deleteVariant(index: number): Promise<void> {
    if (!this.editingProduct?.variants) return;
    const variant = this.editingProduct.variants[index];
    const confirmed = await this.confirmDialog.open(
      this.t('confirm_delete_variant_title'),
      this.t('confirm_delete_variant_message').replace('{name}', variant.variant_name || '')
        + (variant.id && variant.stock_quantity > 0 ? `\n${this.t('confirm_delete_variant_pieces').replace('{pieces}', String(variant.stock_quantity))}` : '')
    );
    if (confirmed) {
      if (variant.id) variant._delete = true;
      else            this.editingProduct.variants.splice(index, 1);
      this.cd.markForCheck();
    }
  }

  editVariantImages(index: number, event?: Event): void {
    if (event) event.stopPropagation();
    this.editingVariantIdx = index;
    const variant = this.editingProduct?.variants?.[index];
    this.editingVariantImages = variant
      ? (variant.images ?? []).map((image: ProductImage) => ({ ...image })) // a chosen file stays a file
      : [];
    this.cd.markForCheck();
  }

  addVariantImage(): void {
    this.editingVariantImages.push({
      image_path: '', alt_text: '', is_primary: false,
      sort_order: this.editingVariantImages.length, file: undefined
    });
    this.cd.markForCheck();
  }

  deleteVariantImage(index: number): void {
    const img = this.editingVariantImages[index];
    if (img.id) img._delete = true;
    else        this.editingVariantImages.splice(index, 1);
    this.cd.markForCheck();
  }

  /** @description Puts the file chosen for a product image into its row. */
  onFileSelected(event: any, index: number): Promise<void> {
    return this.takeImage(event, this.editingProduct?.images?.[index]);
  }

  /** @description Puts the file chosen for a variant image into its row. */
  onVariantImageFileSelected(event: any, index: number): Promise<void> {
    return this.takeImage(event, this.editingVariantImages[index]);
  }

  /**
   * @description The chosen file (a large one shrunk, when the user agrees) with its preview.
   * @param event Change event of the file input.
   * @param image Row of the image; it is held, so a change of the list meanwhile does no harm.
   */
  private async takeImage(event: any, image: ProductImage | undefined): Promise<void> {
    const taken = this.imageFiles.take(event.target);
    this.cd.markForCheck();
    const file = await taken;
    this.cd.markForCheck();
    if (!file || !image) return;
    image.file       = file;
    image.image_path = file.name;
    const reader = new FileReader();
    reader.onload = () => {
      image.url = String(reader.result);
      this.cd.markForCheck();
    };
    reader.readAsDataURL(file);
  }

  get currentEditingVariant() {
    if (this.editingVariantIdx === null || !this.editingProduct?.variants) return null;
    return this.editingProduct.variants[this.editingVariantIdx];
  }

  saveVariantImages(): void {
    if (this.editingVariantIdx !== null && this.editingProduct?.variants?.[this.editingVariantIdx]) {
      this.editingProduct.variants[this.editingVariantIdx].images = this.editingVariantImages.map(img => ({
        ...img,
        variant_id: this.editingProduct?.variants?.[this.editingVariantIdx!]?.id
      }));
      this.editingVariantIdx   = null;
      this.editingVariantImages = [];
      this.cd.markForCheck();
    }
  }

  onVATRateChange(variant: any): void        { this.calcVariantPricesWithoutVat(variant); this.cd.markForCheck(); }
  onPriceWithVATChange(variant: any): void   { this.calcVariantPricesWithoutVat(variant); this.cd.markForCheck(); }

  private calcVariantPricesWithoutVat(variant: any): void {
    if (variant.vat_rate == null) return;
    const rate = 1 + variant.vat_rate / 100;
    variant.price_without_vat_eur = variant.price_with_vat_eur
      ? Math.round((variant.price_with_vat_eur / rate) * 100) / 100
      : 0;
  }

  addImage(): void {
    if (!this.editingProduct) return;
    this.editingProduct.images ??= [];
    const productImages = this.editingProduct.images.filter((img: any) => !img.variant_id);
    this.editingProduct.images.push({
      image_path: '', alt_text: '',
      is_primary: productImages.length === 0,
      sort_order: productImages.length,
      file: undefined
    });
    this.cd.markForCheck();
  }

  async deleteImage(index: number): Promise<void> {
    const confirmed = await this.confirmDialog.open(this.t('confirm_delete_image_title'), this.t('confirm_delete_image_message'));
    if (confirmed && this.editingProduct?.images) {
      const image = this.editingProduct.images[index];
      if (image.id) image._delete = true;
      else          this.editingProduct.images.splice(index, 1);
      this.editingProduct.images.forEach((img: any, idx: number) => {
        if (!img._delete && !img.variant_id) img.sort_order = idx;
      });
      this.cd.markForCheck();
    }
  }

  setPrimaryImage(index: number): void {
    if (!this.editingProduct?.images) return;
    this.editingProduct.images.forEach((img: any, idx: number) => {
      img.is_primary = idx === index && !img.variant_id;
    });
    this.cd.markForCheck();
  }

  /**
   * @description Checks the product; the first problem is told and its part of the form shown.
   * @returns Whether it can be saved.
   */
  validateProduct(): boolean {
    const product = this.editingProduct;
    if (!product) return false;
    const variants = (product.variants ?? []).filter((v: Variant) => !v._delete);
    const refuse = (tab: ProductTab, text: string): boolean => {
      this.formTab = tab;
      this.alertDialogService.open(this.t('validation_title'), text, 'warning');
      this.cd.markForCheck();
      return false;
    };
    const wrongEan = (row: any) => !!row.ean?.trim() && !isValidEan(row.ean);
    const wrongStock = (row: any) => row.stock_quantity != null && (!Number.isInteger(Number(row.stock_quantity)) || Number(row.stock_quantity) < 0);
    const wrongRate = (row: any) => row.vat_rate != null && !(Number(row.vat_rate) >= 0 && Number(row.vat_rate) <= 100);

    // A sale price is lower than the regular one of the same currency.
    const wrongSale = (row: any, regular: number) => [[row.sale_price_eur, regular], ...Object.entries(row.sale_currency_prices ?? {}).map(([code, price]) => [price, row.currency_prices?.[code]])]
      .some(([price, usual]) => price != null && price !== '' && !(Number(price) > 0 && Number(price) < Number(usual ?? 0)));

    if (!product.name?.trim()) return refuse('basic', this.t('validation_name_required'));
    if (wrongStock(product)) return refuse('basic', this.t('validation_stock_invalid'));
    if (wrongRate(product)) return refuse('basic', this.t('validation_vat_invalid'));
    if (product.price_eur > 0 && wrongSale(product, product.price_eur)) return refuse('basic', this.t('error_sale_price'));
    if (product.sale_from && product.sale_to && product.sale_to < product.sale_from) return refuse('basic', this.t('error_sale_days'));
    for (const variant of variants) {
      if (!variant.variant_name) return refuse('variants', this.t('validation_variant_name_required'));
      if (wrongEan(variant)) return refuse('variants', this.t('validation_ean').replace('{code}', variant.ean));
      if (wrongStock(variant)) return refuse('variants', this.t('validation_stock_invalid'));
      if (wrongRate(variant)) return refuse('variants', this.t('validation_vat_invalid'));
      if (wrongSale(variant, this.variantPrice(variant))) return refuse('variants', this.t('error_sale_price'));
      if (!(this.variantPrice(variant) > 0)) return refuse('variants', this.t('validation_variant_price_required').replace('{name}', variant.variant_name));
    }
    // A product with variants may leave its own price empty - it gets the lowest one of them.
    if (!variants.length && !(product.price_eur > 0)) return refuse('basic', this.t('validation_price_required'));
    if (!product.sku?.trim()) return refuse('basic', this.t('validation_sku_required'));
    if (wrongEan(product)) return refuse('basic', this.t('validation_ean').replace('{code}', product.ean));
    if (product.category_id != null && product.category_id < 0) return refuse('basic', this.t('validation_category_invalid'));
    if (product.is_active && !product.category_id && !this.selectedFormCategories.length) return refuse('basic', this.t('validation_active_needs_category'));
    return true;
  }

  /**
   * @description Shown currencies in which an edited variant costs as much as the product though it has another price in euro ("250 CZK").
   * @param variant Edited variant.
   */
  borrowedPrices(variant: any): string {
    const product = this.editingProduct;
    if (!product || variant._delete || !(this.variantPrice(variant) > 0) || this.variantPrice(variant) === Number(product.price_eur)) return '';
    return this.currencies.filter(code => Number(product.currency_prices?.[code]) > 0 && !(Number(variant.currency_prices?.[code]) > 0))
      .map(code => this.formatCurrency(Number(product.currency_prices[code]), code)).join(' · ');
  }

  /** @description Asks before variants are saved that will be sold in a currency for the price of the product. */
  private confirmBorrowedPrices(variants: any[]): Promise<boolean> {
    const rows = variants.map(variant => `${variant.variant_name}: ${this.borrowedPrices(variant)}`).join('; ');
    return this.confirmDialog.open(this.t('borrowed_price_title'), this.t('borrowed_price_message').replace('{variants}', () => rows),
      { confirm: this.t('borrowed_price_confirm'), cancel: this.t('borrowed_price_back') });
  }

  /** @description Price with VAT of an edited variant. */
  private variantPrice(variant: any): number {
    return Number(variant.price_with_vat_eur ?? variant.prices?.price_eur_with_vat ?? 0);
  }

  /**
   * @description Adds the prices in the other currencies to the saved data; an empty one is removed, a currency
   *   that is not shown now keeps its price.
   * @param fd Saved data.
   * @param field Name of the prices.
   * @param prices Prices by currency (missing = the record has none and none was filled in).
   */
  private appendCurrencyPrices(fd: FormData, field: string, prices: Record<string, number | null> | undefined): void {
    for (const [currency, price] of Object.entries(prices ?? {})) fd.append(`${field}[currency_prices][${currency}]`, price ? String(price) : '');
  }

  /**
   * @description Adds the sale prices to the saved data; empty = no sale.
   * @param fd Saved data.
   * @param field Name of the prices.
   * @param row Edited product or variant.
   */
  private appendSale(fd: FormData, field: string, row: any): void {
    fd.append(`${field}[sale_price_eur]`, row.sale_price_eur == null ? '' : String(row.sale_price_eur));
    Object.entries(row.sale_currency_prices ?? {}).forEach(([code, price]) => fd.append(`${field}[sale_currency_prices][${code}]`, price == null ? '' : String(price)));
  }

  /**
   * @description Saves the edited product with its variants, prices and images.
   * @param confirmed What the user has already agreed to: `prices` - some variants cost as much as the product in a currency, `split` - pieces
   *   no variant has taken are written off.
   */
  saveProduct(confirmed: { prices?: boolean; split?: boolean } = {}): void {
    if (this.saving || !this.editingProduct || !this.validateProduct()) return;
    const borrowing = confirmed.prices ? [] : (this.editingProduct.variants ?? []).filter((variant: any) => this.borrowedPrices(variant));
    if (borrowing.length) {
      void this.confirmBorrowedPrices(borrowing).then(agreed => { if (agreed) this.saveProduct({ prices: true }); });
      return;
    }

    const hasMainCategory       = this.editingProduct.category_id > 0;
    const hasAdditionalCategories = this.selectedFormCategories.length > 0;
    const hasAnyCategory        = hasMainCategory || hasAdditionalCategories;

    // The stored rate when the product was not opened by a form that shows it.
    const vatRate         = Number(this.editingProduct.vat_rate ?? this.editingProduct.prices?.vat_rate ?? 21);
    const variantPrices   = this.getVisibleVariants(this.editingProduct).map((v: any) => this.variantPrice(v));
    const priceWithVat    = this.editingProduct.price_eur > 0 || !variantPrices.length ? this.editingProduct.price_eur ?? 0 : Math.min(...variantPrices);

    const fd = new FormData();
    // the name is always set here – validateProduct() refuses products without one
    fd.append('name',                this.editingProduct.name);
    // An empty address is made from the name by the API.
    fd.append('slug',                this.editingProduct.slug ?? '');
    fd.append('sku',                 this.editingProduct.sku ?? '');
    fd.append('ean', this.editingProduct.ean ?? '');
    fd.append('short_description',   this.editingProduct.short_description ?? '');
    fd.append('description',         this.editingProduct.description ?? '');
    fd.append('stock_warning_level', String(this.editingProduct.stock_warning_level ?? 0));
    fd.append('weight',              this.editingProduct.weight == null ? '' : String(this.editingProduct.weight));
    fd.append('unit_code', this.editingProduct.unit_code ?? '');
    fd.append('unit_quantity', this.editingProduct.unit_quantity == null ? '' : String(this.editingProduct.unit_quantity));
    appendTranslations(fd, 'translations', this.editingProduct.translations);
    fd.append('is_active',           (this.editingProduct.is_active && hasAnyCategory) ? '1' : '0');
    fd.append('is_featured',         this.editingProduct.is_featured ? '1' : '0');

    // Empty = none (a chosen one can be taken away again).
    fd.append('supplier_id',         this.editingProduct.supplier_id ? String(this.editingProduct.supplier_id) : '');
    fd.append('supplier_code',          this.editingProduct.supplier_code ?? '');
    fd.append('supplier_min_quantity',  this.editingProduct.supplier_min_quantity == null ? '' : String(this.editingProduct.supplier_min_quantity));
    fd.append('supplier_delivery_days', this.editingProduct.supplier_delivery_days == null ? '' : String(this.editingProduct.supplier_delivery_days));
    fd.append('manufacturer_id',     this.editingProduct.manufacturer_id ? String(this.editingProduct.manufacturer_id) : '');
    fd.append('model_type',          this.editingProduct.model_type ?? '');
    fd.append('safety_info',         this.editingProduct.safety_info ?? '');
    fd.append('gpsr_exempt',         this.editingProduct.gpsr_exempt ? '1' : '0');

    fd.append('category_id', hasMainCategory ? String(this.editingProduct.category_id) : '');
    if (hasAdditionalCategories)
      this.selectedFormCategories.forEach(cat => fd.append('category_ids[]', String(cat.id)));
    else
      fd.append('category_ids', '');

    // A new product gets its pieces, a stored one only the difference (a product with variants none).
    const productStock = this.stockChange(this.editingProduct);
    if (!this.editingProduct.id) fd.append('stock_quantity', String(productStock));
    else if (productStock !== 0 && !this.hasVariants(this.editingProduct)) fd.append('stock_change', String(productStock));

    fd.append('prices[vat_rate]',            String(vatRate));
    fd.append('prices[price_eur_with_vat]',  String(priceWithVat));
    if (this.seesCosts) fd.append('prices[cost_price_eur]', String(this.editingProduct.cost_price_eur ?? 0));
    this.appendCurrencyPrices(fd, 'prices', this.editingProduct.currency_prices);
    this.appendSale(fd, 'prices', this.editingProduct);
    fd.append('prices[sale_from]', this.editingProduct.sale_from ?? '');
    fd.append('prices[sale_to]', this.editingProduct.sale_to ?? '');

    // Images of the variants go with the variants.
    (this.editingProduct.images ?? []).filter((img: any) => !img.variant_id).forEach((img: ProductImage, idx: number) => {
      if (img.id)     fd.append(`images[${idx}][id]`,         String(img.id));
      if (img.file)   fd.append(`images[${idx}][file]`,       img.file);
      fd.append(`images[${idx}][alt_text]`,   img.alt_text ?? '');
      fd.append(`images[${idx}][sort_order]`, String(img.sort_order ?? 0));
      fd.append(`images[${idx}][is_primary]`, img.is_primary ? '1' : '0');
      if (img._delete) fd.append('delete_images[]', String(img.id));
    });

    const activeVariants = (this.editingProduct.variants ?? []).filter((v: Variant) => !v._delete);
    activeVariants.forEach((v: any, idx: number) => {
      if (v.id) fd.append(`variants[${idx}][id]`, String(v.id));
      fd.append(`variants[${idx}][variant_name]`,      v.variant_name      ?? '');
      this.appendValues(fd, `variants[${idx}][attribute_value_ids]`, v.values);
      fd.append(`variants[${idx}][sku_variant]`,       v.sku_variant       ?? '');
      fd.append(`variants[${idx}][ean]`, v.ean ?? '');
      const variantStock = this.stockChange(v);
      if (!v.id) fd.append(`variants[${idx}][stock_quantity]`, String(variantStock));
      else if (variantStock !== 0) fd.append(`variants[${idx}][stock_change]`, String(variantStock));
      fd.append(`variants[${idx}][stock_warning_level]`, v.stock_warning_level == null ? '' : String(v.stock_warning_level));
      appendTranslations(fd, `variants[${idx}][translations]`, v.translations);
      fd.append(`variants[${idx}][supplier_code]`, v.supplier_code ?? '');
      fd.append(`variants[${idx}][weight]`, v.weight == null ? '' : String(v.weight));
      fd.append(`variants[${idx}][unit_quantity]`, v.unit_quantity == null ? '' : String(v.unit_quantity));

      const vVat              = v.vat_rate              ?? v.prices?.vat_rate              ?? vatRate;
      const vPriceWithVat     = v.price_with_vat_eur    ?? v.prices?.price_eur_with_vat    ?? 0;

      fd.append(`variants[${idx}][prices][vat_rate]`,            String(vVat));
      fd.append(`variants[${idx}][prices][price_eur_with_vat]`,  String(vPriceWithVat));
      if (this.seesCosts) fd.append(`variants[${idx}][prices][cost_price_eur]`, String(v.cost_price_eur ?? v.prices?.cost_price_eur ?? 0));
      this.appendCurrencyPrices(fd, `variants[${idx}][prices]`, v.currency_prices);
      this.appendSale(fd, `variants[${idx}][prices]`, v);

      (v.images ?? []).forEach((img: ProductImage, imgIdx: number) => {
        if (img.id)   fd.append(`variants[${idx}][images][${imgIdx}][id]`,   String(img.id));
        if (img.file) fd.append(`variants[${idx}][images][${imgIdx}][file]`, img.file);
        fd.append(`variants[${idx}][images][${imgIdx}][alt_text]`,   img.alt_text ?? '');
        fd.append(`variants[${idx}][images][${imgIdx}][sort_order]`, String(img.sort_order ?? 0));
        if (img._delete) fd.append(`variants[${idx}][delete_images][]`, String(img.id));
      });
    });

    (this.editingProduct.variants ?? []).forEach((v: Variant) => {
      if (v._delete && v.id) fd.append('delete_variants[]', String(v.id));
    });

    if (this.editingProduct.id) {
      fd.append('_method', 'PUT');
      // Another person may have changed the product since the form was opened.
      fd.append('edit_version', this.editingProduct.edit_version ?? '');
      if (this.isSplit && activeVariants.length) {
        fd.append('orders_variant', String(Math.max(0, activeVariants.indexOf(this.editingProduct.orders_variant ?? activeVariants[0]))));
        if (confirmed.split) fd.append('split_confirmed', '1');
      }
    }

    const url = this.editingProduct.id
      ? `${this.apiEndpoint}/${this.editingProduct.id}`
      : this.apiEndpoint;

    this.saving = true;
    this.dataHandler.postQuietly<any>(url, fd).pipe(Core.finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: () => {
        this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('product_saved_message'), 'success');
        this.closeProductForm();
        this.refreshData();
      },
      error: (err) => {
        // Sold meanwhile: more pieces should be taken than there are - nothing was saved.
        if (err?.error?.error_code === 'SHOP_STOCK_SPLIT') { void this.confirmSplit(err.error.pieces); return; }
        if (err?.error?.error_code !== 'SHOP_OUT_OF_STOCK') {
          this.dataHandler.reportError(err);
        } else {
          this.alertDialogService.open(this.i18n.getValue('shared.error'),
            this.t('stock_error_message').replace('{item}', err.error.item).replace('{available}', String(err.error.available)), 'danger');
        }
      }
    });
  }

  /**
   * @description Asks about pieces of the product no variant has taken and saves again with the consent.
   * @param pieces How many are left.
   */
  private async confirmSplit(pieces: number): Promise<void> {
    this.formTab = 'variants';
    this.cd.markForCheck();
    const agreed = await this.confirmDialog.open(this.t('split_confirm_title'), this.t('split_confirm_message').replace('{pieces}', String(pieces)), { confirm: this.t('split_confirm_button') });
    if (agreed) this.saveProduct({ prices: true, split: true });
  }

  getAvailableCategoriesForForm(): Category[] {
    return this.categories.filter(cat =>
      !this.selectedFormCategories.some(s => s.id === cat.id)
    );
  }

  addCategoryToForm(selectElement: HTMLSelectElement): void {
    const categoryId = Number(selectElement.value);
    if (categoryId <= 0) return;
    const cat = this.categories.find(c => c.id === categoryId);
    if (cat && !this.selectedFormCategories.some(c => c.id === categoryId)) {
      this.selectedFormCategories.push(cat);
      if (!this.editingProduct?.category_id || this.editingProduct.category_id === 0)
        if (this.editingProduct) this.editingProduct.category_id = categoryId;
    }
    selectElement.value = '0';
    this.cd.markForCheck();
  }

  removeCategoryFromForm(categoryId: number): void {
    this.selectedFormCategories = this.selectedFormCategories.filter(c => c.id !== categoryId);
    if (this.editingProduct?.category_id === categoryId) {
      this.editingProduct.category_id = this.selectedFormCategories[0]?.id ?? 0;
    }
  }

  setMainCategory(categoryId: number): void {
    if (this.editingProduct) { this.editingProduct.category_id = categoryId; this.cd.markForCheck(); }
  }

  override handleCreateFormOpened(): void {
    this.selectedFormCategories = [];
    this.editingProduct = {
      name: '', slug: '', sku: '', short_description: '', description: '',
      stock_warning_level: DEFAULT_WARNING_LEVEL, is_active: true, is_featured: false,
      category_id: null, unit_code: null, unit_quantity: null, supplier_id: null, manufacturer_id: null, model_type: '', safety_info: '', gpsr_exempt: false,
      price_eur: 0, cost_price_eur: 0, vat_rate: 21, stock_quantity: 0, currency_prices: {},
      sale_price_eur: null, sale_currency_prices: {}, sale_from: '', sale_to: '',
      images: [], variants: []
    };
    this.updateFormFieldsOptions();
    this.formTab = 'basic';
    this.showProductForm = true;
    this.openedState = this.productState();
    this.cd.markForCheck();
  }

  /** @description The form always opens with the whole product - a row of the list has not all of it. */
  override handleEditFormOpened(item: Product): void {
    this.openEditProductForm(item);
  }

  /** The form as it was opened. */
  private openedState = '';

  /** @description The entered values with the chosen categories. */
  private productState(): string {
    return formState([this.editingProduct, this.selectedFormCategories.map(category => category.id)], ['url']);
  }

  /** @description Closes the form when nothing was entered, or after a question. */
  async askCloseProductForm(): Promise<void> {
    if (!this.saving && await mayDiscard(this.productState() !== this.openedState, this.confirmDialog, this.i18n)) this.closeProductForm();
  }

  closeProductForm(): void {
    this.showProductForm        = false;
    this.editingVariantIdx      = null;
    this.editingVariantImages   = [];
    this.editingProduct         = null;
    this.selectedFormCategories = [];
    this.cd.markForCheck();
  }

  /**
   * @description The product opened by a click on its row is shown while its detail or its form is open, also while it is loading (record popup of
   *   BaseDataComponent).
   */
  protected override isRecordViewOpen(): boolean {
    return this.showDetailsModal || this.showProductForm || this.isProcessing;
  }

  /** @description Closes every popup of the product (Back, a deleted product). */
  protected override closeRecordView(): void {
    if (this.showProductForm) this.closeProductForm();
    if (this.showDetailsModal) this.closeDetailsModal();
  }

  /** @description Actions in the footer of the form - variants and images are its own parts. */
  get formActions(): TableButtons[] {
    return this.recordActions.filter(button => !['custom_prod_var', 'custom_prod_img'].includes(button.action));
  }

  /**
   * @description An action of the product popup: Variants and Images open the form of the product on that part; Delete is the shared action.
   * @param action `action` of the button.
   */
  override onRecordAction(action: string): void {
    const product = this.recordItem;
    if (product && (action === 'custom_prod_var' || action === 'custom_prod_img')) {
      const tab: ProductTab = action === 'custom_prod_var' ? 'variants' : 'images';
      if (this.showDetailsModal) this.closeDetailsModal();
      this.openEditProductForm(product, undefined, tab);
      return;
    }
    if (product?.id && action === 'custom_prod_copy') { void this.copyProduct(product); return; }
    // Over the open window - what is entered in the form stays there.
    if (product?.id && action === 'custom_prod_extras') { this.openExtras(product); return; }
    super.onRecordAction(action);
  }

  /** @description Opens the parameters, files and related goods of a product. */
  openExtras(product: Product): void {
    this.extrasOf = { id: product.id!, name: product.name };
    this.cd.markForCheck();
  }

  /** @description Makes a copy of the product and opens it - it is switched off until somebody finishes it. */
  async copyProduct(product: Product): Promise<void> {
    // The copy is made of the stored product - what is entered in the open form would be lost.
    if (this.showProductForm && !await mayDiscard(this.productState() !== this.openedState, this.confirmDialog, this.i18n)) return;
    this.dataHandler.post<Product>(`${this.apiEndpoint}/${product.id}/copy`, {}).pipe(Core.takeUntil(this.destroy$)).subscribe({
      next: copy => {
        this.closeRecordView();
        this.refreshData();
        this.alertDialogService.open(this.t('copied_title'), this.t('copied_message').replace('{name}', copy.name), 'success');
        this.openEditProductForm(copy);
      },
      // The message of the refusal is shown by the data handler.
      error: () => undefined
    });
  }

  /**
   * @description Preview of the address the API makes from the name ("Káva 250 g" -> "kava-250-g").
   * @param text Name of the product.
   */
  public generateSlug(text: string): string {
    return (text ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
      .replace(/[^a-z0-9\s_-]/g, '')
      .replace(/[\s_-]+/g, '-')
      .replace(/^-|-$/g, '');
  }

  getSupplierName(supplierId?: number): string {
    return supplierId ? (this.suppliers.find(s => s.id === supplierId)?.name ?? 'N/A') : '-';
  }

  formatCurrency(value: number, currency = 'EUR'): string {
    if (value == null) return '-';
    return new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency }).format(value);
  }

  /** Units the price can be converted to (UnitPrice::UNITS of the API). */
  readonly units = ['kg', '100g', 'l', '100ml', 'm', 'm2', 'm3', 'pc', 'dose'];

  /** @description What the contents of a package are entered in for a unit: grams, millilitres, or the unit itself. */
  contentsOf(unit: string): string {
    return ({ kg: 'g', '100g': 'g', l: 'ml', '100ml': 'ml' } as Record<string, string>)[unit] ?? unit;
  }

  /** @description Whether a stored product without variants is getting its first ones: its pieces are divided among them. */
  get isSplit(): boolean {
    const product = this.editingProduct;
    return !!product?.id && !(product.variants ?? []).some((variant: any) => variant.id);
  }

  /** @description Pieces of a product without variants, as they are in the form. */
  get ownPieces(): number {
    return Math.max(0, Math.trunc(Number(this.editingProduct?.stock_quantity ?? this.editingProduct?.stock_loaded ?? 0)));
  }

  /** @description Pieces the first variants have not taken yet (negative = they have more than the product had). */
  get piecesLeft(): number {
    return this.ownPieces - this.getVisibleVariants(this.editingProduct).reduce((sum: number, variant: any) => sum + (Math.trunc(Number(variant.stock_quantity)) || 0), 0);
  }

  /** @description Whether the stock of the product is the sum of its variants (no stock of its own). */
  hasVariants(product: any): boolean {
    return this.getVisibleVariants(product).length > 0;
  }

  getVisibleVariants(product: any): any[] {
    return (product?.variants ?? []).filter((v: any) => !v._delete);
  }

  getVisibleImages(product: any, variantId?: number): ProductImage[] {
    const images: ProductImage[] = product?.images ?? [];
    return variantId
      ? images.filter((img: any) => !img._delete && img.image_path && img.variant_id === variantId)
      : images.filter((img: any) => !img._delete && !img.variant_id);
  }

}
