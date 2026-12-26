/**
 * @file password-dialog.service.spec.ts
 * @path src/app/core/services/password-dialog.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of PasswordDialogService + PasswordDialogComponent (shared password
 *   dialog): optional parts rendered from the options / defaults, submit null → closes and
 *   resolves true, a text → stays open with the error, '' → stays open without a text, a thrown
 *   error → the default failure text, cancel / close / overlay → false, a new dialog replaces the
 *   open one, the password is cleared and the scroll lock released; the optional text field
 *   (prefilled, limited, its value passed to submit).
 * @dependencies AdminLocalizationService stub (returns the key path); ScrollLockService spy.
 */

import { TestBed } from '@angular/core/testing';

import { PasswordDialogService } from './password-dialog.service';
import { AdminLocalizationService } from './admin-localization.service';
import { ScrollLockService } from './scroll-lock.service';
import { PasswordDialogComponent } from '../../admin/components/password-dialog/password-dialog.component';

describe('PasswordDialogService', () => {
  let service: PasswordDialogService;
  let scrollLock: jasmine.SpyObj<ScrollLockService>;
  const dialogs = () => document.body.querySelectorAll('app-password-dialog');
  const dialogEl = () => dialogs()[0] as HTMLElement;
  const current = () => (service as any).componentRef?.instance as PasswordDialogComponent | undefined;
  const render = () => (service as any).componentRef?.changeDetectorRef.detectChanges();
  const flushAsync = () => new Promise(resolve => setTimeout(resolve));
  /** The component is loaded with the dialog. */
  const loaded = async () => { await import('../../admin/components/password-dialog/password-dialog.component'); await flushAsync(); };

  /** Types `password` into the open dialog and submits it. */
  const submit = (password: string) => {
    current()!.password = password;
    current()!.submit();
  };

  beforeEach(() => {
    scrollLock = jasmine.createSpyObj('ScrollLockService', ['lock', 'unlock']);
    TestBed.configureTestingModule({
      providers: [
        { provide: AdminLocalizationService, useValue: { getValue: (path: string) => path } },
        { provide: ScrollLockService, useValue: scrollLock },
      ],
    });
    service = TestBed.inject(PasswordDialogService);
  });
  afterEach(() => dialogs().forEach(el => el.remove()));

  /**
   * @description Every optional part from the options; the submit gets the password; null closes.
   * @input title, message, highlight (danger), warning, label, confirm label; submit 'pw' → null.
   * @output texts rendered (highlight data-tone danger, warning box, label), default cancel;
   *   submit called with 'pw'; true; no dialog; scroll lock + unlock; password cleared.
   */
  it('renders the options and closes after a successful submit', async () => {
    const submitFn = jasmine.createSpy('submit').and.resolveTo(null);
    const result = service.open({
      title: 'T', message: 'M', highlight: 'OFF', highlightTone: 'danger', warning: 'W', label: 'L', confirmLabel: 'OK', submit: submitFn,
    });
    await loaded();
    render();
    expect(service.isOpen).toBeTrue();
    expect(dialogEl().querySelector('.am-title')!.textContent).toBe('T');
    expect(dialogEl().querySelector('.pwd-message')!.textContent).toContain('M');
    expect(dialogEl().querySelector('.pwd-highlight')!.getAttribute('data-tone')).toBe('danger');
    expect(dialogEl().querySelector('.pwd-warning')!.textContent).toBe('W');
    expect(dialogEl().querySelector('label')!.textContent).toBe('L');
    expect(dialogEl().querySelector('.am-btn--primary')!.textContent!.trim()).toBe('OK');
    expect(dialogEl().querySelector('.am-btn--secondary')!.textContent!.trim()).toBe('password-dialog.cancel');
    expect(scrollLock.lock).toHaveBeenCalledTimes(1);

    submit('pw');
    expect(current()!.password).toBe('');
    expect(await result).toBeTrue();
    expect(submitFn).toHaveBeenCalledWith('pw', '');
    expect(dialogs().length).toBe(0);
    expect(scrollLock.unlock).toHaveBeenCalledTimes(1);
  });

  /**
   * @description Without the optional parts only the title, the default label and buttons; an
   *   empty password is not submitted.
   * @input title only; submit with an empty password; password 'z' + click on confirm.
   * @output no message / warning / text field; label password-dialog.label; confirm disabled; submit not called;
   *   with a password the confirm button of the footer submits the form ('z').
   */
  it('uses the defaults and needs a password', async () => {
    const submitFn = jasmine.createSpy('submit').and.resolveTo(null);
    service.open({ title: 'T', submit: submitFn });
    await loaded();
    render();
    expect(dialogEl().querySelector('.pwd-message')).toBeNull();
    expect(dialogEl().querySelector('.pwd-warning')).toBeNull();
    expect(dialogEl().querySelector('textarea')).toBeNull();
    expect(dialogEl().querySelector('label')!.textContent).toBe('password-dialog.label');
    expect((dialogEl().querySelector('.am-btn--primary') as HTMLButtonElement).disabled).toBeTrue();
    current()!.submit();
    expect(submitFn).not.toHaveBeenCalled();

    // The confirm button sits in the footer of the frame and submits the form by its id.
    current()!.password = 'z';
    (current() as any).cd.markForCheck();
    render();
    const confirm = dialogEl().querySelector('.am-btn--primary') as HTMLButtonElement;
    expect(confirm.getAttribute('form')).toBe(dialogEl().querySelector('form')!.id);
    confirm.click();
    expect(submitFn).toHaveBeenCalledOnceWith('z', '');
  });

  /**
   * @description Failures keep the dialog open: a text is shown, '' shows none, a thrown error
   *   shows the default failure; then cancel → false.
   * @input submit → 'Wrong'; submit → ''; submit → throws; cancel.
   * @output error 'Wrong'; null; 'password-dialog.failed'; not busy; false; no dialog.
   */
  it('keeps the dialog open on a failure and resolves false on cancel', async () => {
    const answers: Array<() => Promise<string | null>> = [
      () => Promise.resolve('Wrong'), () => Promise.resolve(''), () => Promise.reject(new Error('x')),
    ];
    const result = service.open({ title: 'T', submit: () => answers.shift()!() });
    await loaded();

    submit('a');
    await flushAsync();
    expect(current()!.error).toBe('Wrong');
    expect(current()!.busy).toBeFalse();
    submit('b');
    await flushAsync();
    expect(current()!.error).toBeNull();
    submit('c');
    await flushAsync();
    expect(current()!.error).toBe('password-dialog.failed');

    render();
    (dialogEl().querySelector('.am-close') as HTMLButtonElement).click();
    expect(await result).toBeFalse();
    expect(dialogs().length).toBe(0);
  });

  /**
   * @description The optional text field: rendered above the password with its label, hint,
   *   counter and maximum length, prefilled; the edited text goes to submit with the password.
   *   Without the option there is no field and submit gets ''.
   * @input note {label 'Text', value 'Old', hint 'Seen by visitors', maxLength 20}; text changed
   *   to 'New text'; submit 'pw'.
   * @output textarea with value 'Old', maxlength 20, label 'Text', hint 'Seen by visitors (3 / 20)';
   *   submit('pw', 'New text').
   */
  it('offers an optional text field', async () => {
    const submitFn = jasmine.createSpy('submit').and.resolveTo(null);
    service.open({ title: 'T', note: { label: 'Text', value: 'Old', hint: 'Seen by visitors', maxLength: 20 }, submit: submitFn });
    await loaded();
    render();
    await flushAsync();
    render();
    const area = dialogEl().querySelector('textarea.pwd-note') as HTMLTextAreaElement;
    expect(area.value).toBe('Old');
    expect(area.getAttribute('maxlength')).toBe('20');
    expect(dialogEl().querySelector(`label[for="${area.id}"]`)!.textContent!.trim()).toBe('Text');
    expect(dialogEl().querySelector('.pwd-note-hint')!.textContent!.trim()).toBe('Seen by visitors (3 / 20)');

    current()!.note = 'New text';
    submit('pw');
    await flushAsync();
    expect(submitFn).toHaveBeenCalledOnceWith('pw', 'New text');
  });

  /**
   * @description A new dialog replaces the open one (it resolves false); a late answer of the
   *   replaced one changes nothing; the overlay cancels.
   * @input open A, submit (pending); open B; A's answer null; click the overlay of B.
   * @output A false; one dialog; B without error; B false.
   */
  it('replaces the open dialog', async () => {
    let finishA!: (value: string | null) => void;
    const a = service.open({ title: 'A', submit: () => new Promise(resolve => (finishA = resolve)) });
    await loaded();
    submit('x');
    const b = service.open({ title: 'B', submit: () => Promise.resolve(null) });
    await loaded();
    expect(await a).toBeFalse();
    finishA(null);
    await flushAsync();
    expect(dialogs().length).toBe(1);
    expect(current()!.error).toBeNull();

    render();
    const overlay = dialogEl().querySelector('.am-overlay') as HTMLElement;
    overlay.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
    overlay.click();
    expect(await b).toBeFalse();
    expect(service.isOpen).toBeFalse();
  });

  /**
   * @description A dialog replaced while it is still being loaded is never shown and resolves false.
   * @input open A and B at once; cancel B.
   * @output isOpen at once; A false; one dialog with the title B; B false.
   */
  it('replaces a dialog that is being loaded', async () => {
    const a = service.open({ title: 'A', submit: () => Promise.resolve(null) });
    const b = service.open({ title: 'B', submit: () => Promise.resolve(null) });
    expect(service.isOpen).toBeTrue();
    expect(await a).toBeFalse();
    await loaded();
    render();
    expect([dialogs().length, dialogEl().querySelector('.am-title')!.textContent]).toEqual([1, 'B']);
    current()!.cancel();
    expect([await b, service.isOpen]).toEqual([false, false]);
  });
});
