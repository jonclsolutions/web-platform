/**
 * @file shop-image-files.service.spec.ts
 * @path src/app/apps/shop/admin/shared/shop-image-files.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ShopImageFilesService: files taken as they are, the question about a large one, refused files.
 * @dependencies src/testing/admin-test-helpers.ts
 */

import { TestBed } from '@angular/core/testing';

import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import { SHOP_IMAGE_MAX_BYTES, SHOP_IMAGE_SOURCE_BYTES, ShopImageFilesService } from './shop-image-files.service';

describe('ShopImageFilesService', () => {
  let ctx: AdminTestContext;
  let service: ShopImageFilesService;

  /** A file input with one chosen file of a (pretended) size. */
  const input = (size: number, content: BlobPart = 'x', type = 'image/png'): HTMLInputElement => {
    const file = new File([content], 'a.png', { type });
    Object.defineProperty(file, 'size', { value: size });
    return { files: [file], value: 'C:\\fake\\a.png' } as unknown as HTMLInputElement;
  };
  /** A real small PNG. */
  const png = () => new Promise<Blob>(resolve => {
    const canvas = document.createElement('canvas');
    [canvas.width, canvas.height] = [40, 20];
    canvas.toBlob(blob => resolve(blob!), 'image/png');
  });

  beforeEach(() => {
    ctx = createAdminTestContext();
    TestBed.configureTestingModule({ providers: ctx.providers });
    service = TestBed.inject(ShopImageFilesService);
  });

  /**
   * @description A file within the limit is used without a question.
   * @input  no file; a file of exactly 5 MB
   * @output null; the file; no question
   */
  it('takes a file within the limit', async () => {
    expect(await service.take({ files: [], value: '' } as unknown as HTMLInputElement)).toBeNull();
    const chosen = input(SHOP_IMAGE_MAX_BYTES);
    expect(await service.take(chosen)).toBe(chosen.files![0]);
    expect(chosen.value).not.toBe('');
    expect(ctx.confirm.open).not.toHaveBeenCalled();
  });

  /**
   * @description A larger file is shrunk only when the user agrees; the form waits meanwhile.
   * @input  6 MB, declined; 6 MB, agreed
   * @output null and a cleared input; a WebP copy, busy during the work, a message with the result
   */
  it('asks before it shrinks a large file', async () => {
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    const declined = input(SHOP_IMAGE_MAX_BYTES + 1, await png());
    expect(await service.take(declined)).toBeNull();
    expect(declined.value).toBe('');
    expect(ctx.alert.open).not.toHaveBeenCalled();

    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    const taken = service.take(input(6 * 1024 * 1024, await png()));
    await Promise.resolve();
    await Promise.resolve();
    expect(service.busy).toBeTrue();
    const copy = await taken;
    expect([copy!.name, copy!.type, service.busy]).toEqual(['a.webp', 'image/webp', false]);
    expect(ctx.confirm.open.calls.mostRecent().args[0]).toBe('shop-image.shrink_title');
    expect(ctx.alert.open).toHaveBeenCalledOnceWith('shop-image.shrunk_title', 'shop-image.shrunk_message', 'success');
  });

  /**
   * @description Files that cannot be used are refused with the reason and the input is cleared.
   * @input  a PDF; a file over 50 MB; 6 MB of a damaged image, agreed
   * @output warnings type / too_large / failed; one question only
   */
  it('refuses what cannot be used', async () => {
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    for (const [chosen, reason] of [[input(10, 'x', 'application/pdf'), 'type'], [input(SHOP_IMAGE_SOURCE_BYTES + 1), 'too_large'], [input(6 * 1024 * 1024), 'failed']] as const) {
      expect(await service.take(chosen)).toBeNull();
      expect(chosen.value).toBe('');
      expect(ctx.alert.open.calls.mostRecent().args).toEqual([`shop-image.${reason}_title`, `shop-image.${reason}_message`, 'warning']);
    }
    expect(ctx.confirm.open).toHaveBeenCalledTimes(1);
    expect(service.busy).toBeFalse();
  });
});
