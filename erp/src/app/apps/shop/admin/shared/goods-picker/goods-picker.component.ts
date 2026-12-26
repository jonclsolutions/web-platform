/**
 * @file goods-picker.component.ts
 * @path src/app/apps/shop/admin/shared/goods-picker/goods-picker.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Field for choosing goods: the typed text is searched for in the catalogue by the page, the found goods are offered below the field.
 *   The whole catalogue is never loaded, so it works with thousands of products and on a phone.
 * @dependencies AdminLocalizationService (section shop-stock, keys picker_*)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, ElementRef, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Observable, Subject, catchError, debounceTime, of, switchMap } from 'rxjs';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';

/** Found goods as the list shows them. */
export interface PickedGoods { label: string; note?: string; }

/** Pause in typing before the catalogue is searched. */
const TYPING_PAUSE = 250;

/**
 * @description Combobox with the goods (WAI-ARIA pattern: arrows, Enter, Escape).
 * @usage <label for="item-0">…</label> <app-goods-picker fieldId="item-0" [selected]="name" [search]="searchGoods" (picked)="…($event)" />
 */
@Component({
  selector: 'app-goods-picker',
  standalone: true,
  templateUrl: './goods-picker.component.html',
  styleUrls: ['./goods-picker.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class GoodsPickerComponent<T extends PickedGoods = PickedGoods> implements OnInit {
  @Input({ required: true }) fieldId = '';
  /** Name of the chosen goods, '' = nothing chosen. */
  @Input() selected = '';
  @Input() disabled = false;
  /** Searches the catalogue ('' = the first goods). */
  @Input({ required: true }) search!: (text: string) => Observable<T[]>;
  @Output() picked = new EventEmitter<T>();

  /** Typed text, null = the field shows the chosen goods. */
  text: string | null = null;
  /** Offered goods, null = the list is closed. */
  found: T[] | null = null;
  searching = false;
  /** The goods Enter chooses. */
  active = 0;

  readonly i18n = inject(AdminLocalizationService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly destroyRef = inject(DestroyRef);
  private readonly texts = new Subject<string>();

  ngOnInit(): void {
    this.texts.pipe(
      debounceTime(TYPING_PAUSE),
      // A failed search offers nothing, the next one works again.
      switchMap(text => this.search(text).pipe(catchError(() => of<T[]>([])))),
      takeUntilDestroyed(this.destroyRef)
    ).subscribe(found => {
      this.searching = false;
      if (this.text === null) return; // left meanwhile
      this.found = found;
      this.active = 0;
      this.cd.markForCheck();
    });
  }

  /** @description Text of the picker. */
  t(key: string): string {
    return this.i18n.getValue(`shop-stock.picker_${key}`);
  }

  /** @description What the search is doing, for a reader too. */
  get state(): string {
    if (this.text === null) return '';
    if (this.searching) return this.text ? this.t('searching') : '';
    return this.found && !this.found.length ? this.t('nothing') : '';
  }

  /** @description The field was entered: its text can be typed over and the first goods are offered. */
  open(input: HTMLInputElement): void {
    if (this.text !== null) return;
    this.look('');
    this.text = this.selected;
    input.select();
  }

  /** @description Another text: its goods are looked for. */
  look(text: string): void {
    this.text = text;
    this.searching = true;
    this.texts.next(text.trim());
  }

  /** @description Keys of the list; Enter never sends the form, Escape closes only the list. */
  onKey(event: KeyboardEvent): void {
    if (event.key === 'Enter') {
      event.preventDefault();
      const goods = this.found?.[this.active];
      if (goods && !this.searching) this.pick(goods);
    } else if (event.key === 'Escape' && this.text !== null) {
      event.stopPropagation();
      this.close();
    } else if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && this.found?.length) {
      event.preventDefault();
      this.active = (this.active + (event.key === 'ArrowDown' ? 1 : -1) + this.found.length) % this.found.length;
      this.host.nativeElement.querySelectorAll('[role=option]')[this.active]?.scrollIntoView({ block: 'nearest' });
    }
  }

  /** @description The goods were chosen. */
  pick(goods: T): void {
    this.close();
    this.picked.emit(goods);
  }

  /** @description Closes the list, the field shows the chosen goods again. */
  close(): void {
    this.text = null;
    this.found = null;
    this.searching = false;
  }
}
