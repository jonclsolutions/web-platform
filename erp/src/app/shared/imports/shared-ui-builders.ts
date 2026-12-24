/**
 * @file shared-ui-builders.ts
 * @path src/app/shared/imports/shared-ui-builders.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description SHARED_UI_BUILDERS - the imports of a list page of the administration in one
 *   array: forms, the table / trash / form / filter / details / pagination / button / action menu /
 *   row button builders and the permission directive.
 * @dependencies the builder components of admin/components/builders, HasPermissionDirective, @angular/forms.
 */

import { CommonModule } from '@angular/common';
import { FormsModule, ReactiveFormsModule } from '@angular/forms';
import { TableBuilderComponent } from '../../admin/components/builders/table-builder/table-builder.component';
import { TrashTableBuilderComponent } from '../../admin/components/builders/trash-table-builder/trash-table-builder.component';
import { FormBuilderComponent } from '../../admin/components/builders/form-builder/form-builder.component';
import { FilterFormBuilderComponent } from '../../admin/components/builders/filter-form-builder/filter-form-builder.component';
import { DetailsBuilderComponent } from '../../admin/components/builders/details-builder/details-builder.component';
import { PaginationButtonsBuilderComponent } from '../../admin/components/builders/pagination-buttons-builder/pagination-buttons-builder.component';
import { HasPermissionDirective } from '../../core/directives/has-permission.directive';
import { ButtonBuilderComponent } from '../../admin/components/builders/button-builder/button-builder.component';
import { ActionMenuBuilderComponent } from '../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { RowButtonBuilderComponent } from '../../admin/components/builders/row-button-builder/row-button-builder.component';
import { AdminIconComponent } from '../../admin/components/admin-icon/admin-icon.component';
export const SHARED_UI_BUILDERS = [
  CommonModule,
  FormsModule,
  ReactiveFormsModule,
  TableBuilderComponent,
  TrashTableBuilderComponent,
  FormBuilderComponent,
  FilterFormBuilderComponent,
  DetailsBuilderComponent,
  PaginationButtonsBuilderComponent,
  HasPermissionDirective,
  ButtonBuilderComponent,
  ActionMenuBuilderComponent,
  RowButtonBuilderComponent,
  AdminIconComponent
] as const;
