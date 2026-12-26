/**
 * @file alert-dialog.service.spec.ts
 * @path src/app/core/services/alert-dialog.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AlertDialogService: one toast container mounted to <body> lazily,
 *   every open() adds a toast and its promise resolves when exactly that toast is closed.
 * @dependencies
 * - Real AlertDialogComponent created dynamically; container element removed after each test.
 */

import { TestBed } from '@angular/core/testing';

import { AlertDialogService } from './alert-dialog.service';
import { AlertDialogComponent } from '../../admin/components/alert-dialog/alert-dialog.component';

describe('AlertDialogService', () => {
  let service: AlertDialogService;
  /** The container is loaded and the promises are answered. */
  const settled = async () => { await service.preload(); await new Promise(resolve => setTimeout(resolve)); };
  const containers = () => document.body.querySelectorAll('app-alert-dialog');

  beforeEach(() => {
    TestBed.configureTestingModule({});
    service = TestBed.inject(AlertDialogService);
  });
  afterEach(() => containers().forEach(el => el.remove()));

  /**
   * @description Two toasts share one container; closing the second resolves only its promise;
   *   the type defaults to 'info'.
   * @input open('A', 'a', 'warning'); open('B', 'b'); ok() on the second toast.
   * @output 1 container, 2 toasts (B first, type info); second promise resolved, first pending.
   */
  it('mounts one container and resolves the promise of the closed toast', async () => {
    expect(containers().length).toBe(0);
    let first = false;
    let second = false;
    service.open('A', 'a', 'warning').then(() => (first = true));
    service.open('B', 'b').then(() => (second = true));
    await settled();

    expect(containers().length).toBe(1);
    const instance = (service as any).componentRef.instance as AlertDialogComponent;
    expect(instance.toasts.map(t => [t.title, t.type])).toEqual([['B', 'info'], ['A', 'warning']]);

    instance.ok(instance.toasts[0].id);
    await settled();
    expect(second).toBeTrue();
    expect(first).toBeFalse();

    instance.ok(instance.toasts.find(t => t.title === 'A')!.id);
    await settled();
    expect(first).toBeTrue();
  });

  /**
   * @description A close event for an unknown toast id is ignored.
   * @input toastClosed.emit(999) after one open().
   * @output Pending promise stays pending, no error.
   */
  it('ignores close events of unknown toasts', async () => {
    let resolved = false;
    service.open('A', 'a', 'danger').then(() => (resolved = true));
    await settled();
    (service as any).componentRef.instance.toastClosed.emit(999);
    await settled();
    expect(resolved).toBeFalse();
  });
});
