/**
 * @file save-blob.spec.ts
 * @path src/app/shared/utils/save-blob.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of saveBlob().
 * @dependencies none
 */

import { fakeAsync, tick } from '@angular/core/testing';

import { saveBlob } from './save-blob';

describe('saveBlob', () => {
  /** @description The file is offered under its name; its address is given back later. @input a blob @output one click on a link with the name; revoked after 10 s */
  it('offers the file and releases its address', fakeAsync(() => {
    const clicked: HTMLAnchorElement[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { clicked.push(this); });
    spyOn(URL, 'createObjectURL').and.returnValue('blob:1');
    const revoked = spyOn(URL, 'revokeObjectURL');
    saveBlob(new Blob(['x']), 'FV1.pdf');
    expect(clicked.map(link => [link.download, link.href])).toEqual([['FV1.pdf', 'blob:1']]);
    expect(revoked).not.toHaveBeenCalled();
    tick(10_000);
    expect(revoked).toHaveBeenCalledOnceWith('blob:1');
  }));
});
