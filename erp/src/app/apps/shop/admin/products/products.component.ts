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
 * - ResourceCacheService: TTL cache of the lookup data (categories, suppliers), 5 min.
 * - Config.create* factory functions: i18n-aware definitions.
 * - AdminModalComponent: the frame of the product popups (detail, form, variants, variant images, images).
 * @note Product and variant images: JPG / PNG / WebP up to 5 MB (PRODUCT_IMAGE_TYPES /
 *   PRODUCT_IMAGE_MAX_BYTES - the same as StoreShopProductRequest / UpdateShopProductRequest), checked
 *   when the file is chosen, so a wrong file is refused before anything is sent.
 */

import { Component, ChangeDetectionStrategy, OnInit, OnDestroy, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';
import { Variant, ProductImage, Category, Supplier, Product } from './';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { GraphBuilderComponent } from '../../../../admin/components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../../shared/interfaces/graph-format';
import * as Config from './products.config';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { RecordActionsComponent } from '../../../../admin/components/record-actions/record-actions.component';
import { AdminDatePipe } from '../../../../admin/shared-date/admin-date.pipe';
import { RecordAuthorshipComponent } from '../../../../admin/components/record-history/record-authorship.component';
import { HistoryFieldsMemo } from '../../../../admin/components/record-history/record-history';

/** Image types the API takes for product and variant images (`mimes:jpeg,png,jpg,webp`). */
export const PRODUCT_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

/** Largest product / variant image the API takes (`max:5120` kB). */
export const PRODUCT_IMAGE_MAX_BYTES = 5 * 1024 * 1024;

@Component({
  selector: 'app-products',
  standalone: true,
  imports: [AdminDatePipe, CommonModule, FormsModule, SHARED_UI_BUILDERS, ActionMenuBuilderComponent, GraphBuilderComponent, PageHeaderComponent, AdminModalComponent, RecordActionsComponent, RecordAuthorshipComponent],
  templateUrl: './products.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css', '../shared-styles/list-page.css', '../../../../admin/shared-styles/modal.css', './products.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ProductsComponent extends BaseDataComponent<Product> implements OnInit, OnDestroy {
  /** `accept` of the image inputs - only the types the API takes. */
  readonly imageAccept = PRODUCT_IMAGE_TYPES.join(',');

  /** Labels / choices of the fields for the history of a product (issue #82). */
  readonly historyFields = new HistoryFieldsMemo();

  override apiEndpoint: string = 'shop/products';

  protected override translationSection: string = 'shop-products';

  /** List preset of the calendar link ("waiting for you"): `?preset=low_stock` - see BaseDataComponent.linkPresets. */

  protected override readonly linkPresets = ['low_stock'];

  public override t(key: string): string {
    return this.i18n.getValue(`shop-products.${key}`);
  }

  tableCaption: string = '';

  private resourceCache = inject(ResourceCacheService);
  private readonly CATEGORIES_CACHE_KEY = 'shop-products:categories';
  private readonly SUPPLIERS_CACHE_KEY = 'shop-products:suppliers';
  private readonly LOOKUP_TTL_MS = 5 * 60 * 1000;

  categories: Category[] = [];
  suppliers: Supplier[] = [];

  showProductForm   = false;
  showVariantsModal = false;
  showImagesModal   = false;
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

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router,
    private confirmDialog: ConfirmDialogService
  ) {
    super(dataHandler, cd, genericTableService);

    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.toolbarButtons = Config.createToolbarButtons(this.i18n).map(btn =>
        btn.permission && !this.permissionService.hasPermission(btn.permission) ? { ...btn, showIf: false } : btn);
      this.buttons = Config.createProductButtons(this.i18n);
      this.productColumns = Config.createProductColumns(this.i18n);
      this.trashProductColumns = Config.createTrashProductColumns(this.i18n);
      this.filterColumns = Config.createFilterColumns(this.i18n);
      this.formFields = Config.createProductFormFields(this.i18n);
      this.detailsColumns = Config.createProductDetailsColumns(this.i18n);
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
    this.loadSuppliers();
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

  closeDetailsModal(): void {
    this.showDetailsModal = false;
    this.selectedProductForDetail = null;
    this.cd.markForCheck();
  }

  openEditProductForm(product: Product, event?: Event): void {
    if (event) event.stopPropagation();
    if (this.isProcessing || !product.id) return;
    this.isProcessing = true;
    this.loadingService.show();

    this.getItemDetails(product.id).pipe(
      Core.finalize(() => { this.loadingService.hide(); this.isProcessing = false; this.cd.markForCheck(); }),
      Core.takeUntil(this.destroy$)
    ).subscribe({
      next: (fullProduct: any) => {
        fullProduct.price_eur      = fullProduct.prices?.price_eur_with_vat ?? 0;
        fullProduct.cost_price_eur = fullProduct.prices?.cost_price_eur     ?? 0;

        if (fullProduct.variants) {
          fullProduct.variants = fullProduct.variants.map((v: any) => ({
            ...v,
            vat_rate:              v.prices?.vat_rate              ?? v.vat_rate              ?? 21,
            price_with_vat_eur:    v.prices?.price_eur_with_vat    ?? v.price_with_vat_eur    ?? 0,
            price_without_vat_eur: v.prices?.price_eur_without_vat ?? v.price_without_vat_eur ?? 0,
            cost_price_eur:        v.prices?.cost_price_eur        ?? 0,
          }));
        }

        this.editingProduct = { ...fullProduct };
        this.updateFormFieldsOptions();
        this.showProductForm = true;
        this.cd.markForCheck();
      }
    });
  }

  openVariantsModal(product: Product, event?: Event): void {
    if (event) event.stopPropagation();
    if (this.isProcessing) return;
    this.isProcessing = true;
    this.selectedProduct = product;
    this.loadingService.show();

    this.getItemDetails(product.id).pipe(
      Core.finalize(() => { this.loadingService.hide(); this.isProcessing = false; this.cd.markForCheck(); }),
      Core.takeUntil(this.destroy$)
    ).subscribe({
      next: (fullProduct: any) => {
        fullProduct.price_eur      = fullProduct.prices?.price_eur_with_vat ?? 0;
        fullProduct.cost_price_eur = fullProduct.prices?.cost_price_eur     ?? 0;

        if (fullProduct.variants) {
          fullProduct.variants = fullProduct.variants.map((v: any) => ({
            ...v,
            vat_rate:              v.prices?.vat_rate              ?? v.vat_rate              ?? 21,
            price_with_vat_eur:    v.prices?.price_eur_with_vat    ?? v.price_with_vat_eur    ?? 0,
            price_without_vat_eur: v.prices?.price_eur_without_vat ?? v.price_without_vat_eur ?? 0,
          }));
        }
        this.editingProduct = { ...fullProduct };
        this.showVariantsModal = true;
        this.cd.markForCheck();
      },
      error: () => { this.isProcessing = false; }
    });
  }

  addVariant(): void {
    if (!this.editingProduct) return;
    this.editingProduct.variants ??= [];
    this.editingProduct.variants.push({
      variant_name: '', attribute_1_name: '', attribute_1_value: '',
      attribute_2_name: '', attribute_2_value: '', sku_variant: '',
      price_with_vat_eur: 0, price_without_vat_eur: 0,
      vat_rate: 21, stock_quantity: 0, images: []
    });
    this.cd.markForCheck();
  }

  async deleteVariant(index: number): Promise<void> {
    if (!this.editingProduct?.variants) return;
    const variant = this.editingProduct.variants[index];
    const confirmed = await this.confirmDialog.open(
      this.t('confirm_delete_variant_title'),
      this.t('confirm_delete_variant_message').replace('{name}', variant.variant_name || '')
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
      ? JSON.parse(JSON.stringify(variant.images || []))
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

  /**
   * @description The chosen image file when the API takes it (PRODUCT_IMAGE_TYPES, at most
   *   PRODUCT_IMAGE_MAX_BYTES); otherwise a warning, the input is cleared and null is returned.
   * @param event Change event of the file input.
   * @returns The file, or null (nothing chosen / refused).
   */
  private acceptedImage(event: any): File | null {
    const file: File | undefined = event.target.files?.[0];
    if (!file) return null;
    const refused = !PRODUCT_IMAGE_TYPES.includes(file.type)
      ? ['file_type_title', 'file_type_message']
      : file.size > PRODUCT_IMAGE_MAX_BYTES ? ['file_too_large_title', 'file_too_large_message'] : null;
    if (refused) {
      this.alertDialogService.open(this.t(refused[0]), this.t(refused[1]), 'warning');
      event.target.value = '';
      return null;
    }
    return file;
  }

  onFileSelected(event: any, index: number): void {
    const file = this.acceptedImage(event);
    if (!file) return;
    if (this.editingProduct?.images) {
      this.editingProduct.images[index].file       = file;
      this.editingProduct.images[index].image_path = file.name;
      const reader = new FileReader();
      reader.onload = (e: any) => {
        this.editingProduct!.images![index].url = e.target.result;
        this.cd.markForCheck();
      };
      reader.readAsDataURL(file);
    }
  }

  onVariantImageFileSelected(event: any, index: number): void {
    const file = this.acceptedImage(event);
    if (!file) return;
    if (this.editingVariantImages[index]) {
      this.editingVariantImages[index].file       = file;
      this.editingVariantImages[index].image_path = file.name;
      const reader = new FileReader();
      reader.onload = (e: any) => {
        this.editingVariantImages[index].url = e.target.result;
        this.cd.markForCheck();
      };
      reader.readAsDataURL(file);
    }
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

  closeVariantsModal(): void {
    this.showVariantsModal    = false;
    this.editingVariantIdx    = null;
    this.editingVariantImages = [];
    this.cd.markForCheck();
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

  openImagesModal(product: Product, event?: Event): void {
    if (event) event.stopPropagation();
    if (this.isProcessing) return;
    this.isProcessing = true;
    this.selectedProduct = product;
    this.loadingService.show();

    this.getItemDetails(product.id).pipe(
      Core.finalize(() => { this.loadingService.hide(); this.isProcessing = false; this.cd.markForCheck(); }),
      Core.takeUntil(this.destroy$)
    ).subscribe({
      next: (fullProduct: any) => {
        fullProduct.price_eur      = fullProduct.prices?.price_eur_with_vat ?? 0;
        fullProduct.cost_price_eur = fullProduct.prices?.cost_price_eur     ?? 0;
        this.editingProduct = { ...fullProduct };
        this.showImagesModal = true;
        this.cd.markForCheck();
      },
      error: () => { this.isProcessing = false; }
    });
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

  closeImagesModal(): void {
    this.showImagesModal = false;
    this.cd.markForCheck();
  }

  validateProduct(): boolean {
    if (!this.editingProduct) return false;

    if (!this.editingProduct.name?.trim()) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_name_required'), 'warning');
      return false;
    }

    if (this.showImagesModal) return true;

    const activeVariants = (this.editingProduct.variants || []).filter((v: Variant) => !v._delete);

    if (this.showVariantsModal) {
      for (const v of activeVariants) {
        if (!v.variant_name) {
          this.alertDialogService.open(this.t('validation_title'), this.t('validation_variant_name_required'), 'warning');
          return false;
        }
        const priceEur = v.prices?.price_eur_with_vat ?? v.price_with_vat_eur;
        if (!priceEur || priceEur <= 0) {
          this.alertDialogService.open(this.t('validation_title'), this.t('validation_variant_price_required').replace('{name}', v.variant_name), 'warning');
          return false;
        }
      }
      return true;
    }

    if (activeVariants.length === 0) {
      if (!this.editingProduct.price_eur || this.editingProduct.price_eur <= 0) {
        this.alertDialogService.open(this.t('validation_title'), this.t('validation_price_required'), 'warning');
        return false;
      }
    } else {
      for (const v of activeVariants) {
        if (!v.variant_name) {
          this.alertDialogService.open(this.t('validation_title'), this.t('validation_variant_name_required'), 'warning');
          return false;
        }
        const priceEur = v.prices?.price_eur_with_vat ?? v.price_with_vat_eur;
        if (!priceEur || priceEur <= 0) {
          this.alertDialogService.open(this.t('validation_title'), this.t('validation_variant_price_required').replace('{name}', v.variant_name), 'warning');
          return false;
        }
      }
    }

    if (!this.editingProduct.sku?.trim()) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_sku_required'), 'warning');
      return false;
    }

    if (this.editingProduct.category_id && this.editingProduct.category_id < 0) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_category_invalid'), 'warning');
      return false;
    }

    return true;
  }

  saveProduct(): void {
    if (!this.editingProduct || !this.validateProduct()) return;

    const hasMainCategory       = this.editingProduct.category_id > 0;
    const hasAdditionalCategories = this.selectedFormCategories.length > 0;
    const hasAnyCategory        = hasMainCategory || hasAdditionalCategories;

    if (this.editingProduct.is_active && !hasAnyCategory) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_active_needs_category'), 'warning');
      return;
    }

    const vatRate         = this.editingProduct.vat_rate ?? 21;
    const priceWithVat    = this.editingProduct.price_eur ?? 0;
    const priceWithoutVat = Math.round((priceWithVat / (1 + vatRate / 100)) * 100) / 100;

    const fd = new FormData();
    // the name is always set here – validateProduct() refuses products without one
    fd.append('name',                this.editingProduct.name);
    fd.append('slug',                this.editingProduct.slug || this.generateSlug(this.editingProduct.name));
    fd.append('sku',                 this.editingProduct.sku ?? '');
    fd.append('short_description',   this.editingProduct.short_description ?? '');
    fd.append('description',         this.editingProduct.description ?? '');
    fd.append('stock_warning_level', String(this.editingProduct.stock_warning_level ?? 0));
    fd.append('is_active',           (this.editingProduct.is_active && hasAnyCategory) ? '1' : '0');
    fd.append('is_featured',         this.editingProduct.is_featured ? '1' : '0');

    if (this.editingProduct.supplier_id)
      fd.append('supplier_id', String(this.editingProduct.supplier_id));

    fd.append('category_id', hasMainCategory ? String(this.editingProduct.category_id) : '');

    if (hasAdditionalCategories)
      this.selectedFormCategories.forEach(cat => fd.append('category_ids[]', String(cat.id)));
    else
      fd.append('category_ids', '');

    fd.append('prices[vat_rate]',            String(vatRate));
    fd.append('prices[price_eur_with_vat]',  String(priceWithVat));
    fd.append('prices[price_eur_without_vat]', String(priceWithoutVat));
    fd.append('prices[cost_price_eur]',      String(this.editingProduct.cost_price_eur ?? 0));

    (this.editingProduct.images ?? []).forEach((img: ProductImage, idx: number) => {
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
      fd.append(`variants[${idx}][attribute_1_name]`,  v.attribute_1_name  ?? '');
      fd.append(`variants[${idx}][attribute_1_value]`, v.attribute_1_value ?? '');
      fd.append(`variants[${idx}][attribute_2_name]`,  v.attribute_2_name  ?? '');
      fd.append(`variants[${idx}][attribute_2_value]`, v.attribute_2_value ?? '');
      fd.append(`variants[${idx}][sku_variant]`,       v.sku_variant       ?? '');
      fd.append(`variants[${idx}][stock_quantity]`,    String(v.stock_quantity ?? 0));

      const vVat              = v.vat_rate              ?? v.prices?.vat_rate              ?? vatRate;
      const vPriceWithVat     = v.price_with_vat_eur    ?? v.prices?.price_eur_with_vat    ?? 0;
      const vPriceWithoutVat  = v.price_without_vat_eur ?? v.prices?.price_eur_without_vat ?? 0;

      fd.append(`variants[${idx}][prices][vat_rate]`,            String(vVat));
      fd.append(`variants[${idx}][prices][price_eur_with_vat]`,  String(vPriceWithVat));
      fd.append(`variants[${idx}][prices][price_eur_without_vat]`, String(vPriceWithoutVat));
      fd.append(`variants[${idx}][prices][cost_price_eur]`,      String(v.cost_price_eur ?? 0));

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

    if (this.editingProduct.id) fd.append('_method', 'PUT');

    const url = this.editingProduct.id
      ? `${this.apiEndpoint}/${this.editingProduct.id}`
      : this.apiEndpoint;

    this.dataHandler.post<any>(url, fd).subscribe({
      next: () => {
        this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('product_saved_message'), 'success');
        this.closeProductForm();
        this.closeVariantsModal();
        this.closeImagesModal();
        this.refreshData();
      }
    });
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
      stock_warning_level: 0, is_active: true, is_featured: false,
      category_id: null, supplier_id: null,
      price_eur: 0, cost_price_eur: 0,
      images: [], variants: []
    };
    this.updateFormFieldsOptions();
    this.showProductForm = true;
    this.cd.markForCheck();
  }

  override handleEditFormOpened(item: Product): void {
    this.editingProduct = JSON.parse(JSON.stringify(item));
    if (this.editingProduct) {
      this.editingProduct.variants    = this.editingProduct.variants ?? [];
      this.editingProduct.images      = this.editingProduct.images   ?? [];
      this.editingProduct.category_id = item.category_id ?? 0;
      this.editingProduct.price_eur      = item.prices?.price_eur_with_vat  ?? this.editingProduct.price_eur   ?? 0;
      this.editingProduct.cost_price_eur = item.prices?.cost_price_eur       ?? 0;
      this.selectedFormCategories = item.categories ? [...item.categories] : [];
    }
    this.showProductForm = true;
    this.cd.markForCheck();
  }

  closeProductForm(): void {
    this.showProductForm        = false;
    this.editingProduct         = null;
    this.selectedFormCategories = [];
    this.cd.markForCheck();
  }

  /**
   * @description The product opened by a click on its row is shown while its detail, its form or
   *   its Variants / Images editor is open, also while it is loading (record popup of
   *   BaseDataComponent).
   */
  protected override isRecordViewOpen(): boolean {
    return this.showDetailsModal || this.showProductForm || this.showVariantsModal || this.showImagesModal || this.isProcessing;
  }

  /** @description Closes every popup of the product (Back, a deleted product). */
  protected override closeRecordView(): void {
    if (this.showVariantsModal) this.closeVariantsModal();
    if (this.showImagesModal) this.closeImagesModal();
    if (this.showProductForm) this.closeProductForm();
    if (this.showDetailsModal) this.closeDetailsModal();
  }

  /**
   * @description An action of the product popup. Variants and Images edit the same product data
   *   as the product form, so they replace the form / detail (as before from the table) instead
   *   of opening over it; Delete is the shared action.
   * @param action `action` of the button.
   */
  override onRecordAction(action: string): void {
    const product = this.recordItem;
    if (product && (action === 'custom_prod_var' || action === 'custom_prod_img')) {
      if (this.showProductForm) this.closeProductForm();
      if (this.showDetailsModal) this.closeDetailsModal();
      // Opened at once (not through the table) - the record stays shown while it loads.
      if (action === 'custom_prod_var') this.openVariantsModal(product);
      else this.openImagesModal(product);
      return;
    }
    super.onRecordAction(action);
  }

  public generateSlug(text: string): string {
    return text.toLowerCase()
      .replace(/[^\w\s-]/g, '')
      .replace(/\s+/g, '-')
      .replace(/-+/g, '-');
  }

  getSupplierName(supplierId?: number): string {
    return supplierId ? (this.suppliers.find(s => s.id === supplierId)?.name ?? 'N/A') : '-';
  }

  formatCurrency(value: number, currency = 'EUR'): string {
    if (value == null) return '-';
    return new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency }).format(value);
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
