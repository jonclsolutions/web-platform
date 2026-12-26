/**
 * @file scan-field.component.ts
 * @path src/app/apps/shop/admin/shared/scan-field/scan-field.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Field for a code scanner: a read code (the scanner ends it by Enter) goes to the page, the field stays ready for the next one and the answer is told below it.
 * @dependencies scan.ts
 */

import { ChangeDetectionStrategy, Component, EventEmitter, Input, Output } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { scannedCode } from '../scan';

/** Answer to a read code. */
export interface ScanAnswer { ok: boolean; text: string; }

/**
 * @description Input of a scanner.
 * @usage <app-scan-field fieldId="receipt-scan" [label]="t('scan_label')" [answer]="answer" (scanned)="…($event)" />
 */
@Component({
  selector: 'app-scan-field',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './scan-field.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css'],
  // The legend of a group floats - the field stays below it.
  styles: [':host { display: block; clear: both; }'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ScanFieldComponent {
  @Input({ required: true }) fieldId = '';
  @Input({ required: true }) label = '';
  @Input() hint = '';
  /** What the last code did. */
  @Input() answer: ScanAnswer | null = null;
  @Output() scanned = new EventEmitter<string>();

  text = '';

  /** @description Hands the code over and empties the field; Enter must not send the form around. */
  read(event: Event): void {
    event.preventDefault();
    const code = scannedCode(this.text);
    this.text = '';
    if (code) this.scanned.emit(code);
  }
}
