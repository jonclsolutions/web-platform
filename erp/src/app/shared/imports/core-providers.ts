/**
 * @file core-providers.ts
 * @path src/app/shared/imports/core-providers.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Barrel of the services, rxjs helpers and types a page of the administration usually
 *   needs (DataHandler, AuthService, dialogs, PermissionService, …) - one import line for a page.
 * @dependencies shared-config.ts, the core services it re-exports, rxjs, @angular/core, @angular/router.
 */

export * from './shared-config';
export {
  ChangeDetectorRef,
} from '@angular/core';
export { Router } from '@angular/router';
export {
  Subject,
  Observable,
  throwError,
  of,
  forkJoin
} from 'rxjs';
export type { MonoTypeOperatorFunction } from 'rxjs';
export {
  finalize,
  takeUntil,
  catchError,
  tap,
  retry
} from 'rxjs/operators';
export { HttpErrorResponse } from '@angular/common/http';
export { map } from 'rxjs';
export { DataHandler } from '../../core/services/data-handler.service';
export { GenericTableService } from '../../core/services/generic-table.service';
export { AuthService } from '../../core/auth/auth.service';
export { AlertDialogService } from '../../core/services/alert-dialog.service';
export { PermissionService } from '../../core/auth/services/permission.service';
export { LoadingService } from '../../core/services/loading.service';
export type {
  OnInit,
  OnDestroy,
  OnChanges,
  SimpleChanges
} from '@angular/core';
export type {
  FilterParams,
  PaginatedResponse
} from '../../core/services/generic-table.service';
