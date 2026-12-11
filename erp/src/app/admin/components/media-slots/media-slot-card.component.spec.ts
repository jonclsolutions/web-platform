/**
 * @file media-slot-card.component.spec.ts
 * @path src/app/admin/components/media-slots/media-slot-card.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of MediaSlotCardComponent (one medium of a public page): preview of the
 *   default / stored file with its state and the crop of the page, hints, read-only mode, the
 *   checks before an upload (type / extension, size, dimensions, small / other shape asked -
 *   nothing sent), a large image scaled down in the browser, the upload of an image / poster with its progress, an upload aborted with the
 *   card, the empty video slot and the reset to the default after a confirmation.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (DataHandler spy, i18n stub, alert + confirm spies).
 */

import { ComponentFixture, TestBed, fakeAsync, flush } from '@angular/core/testing';
import { Subject, of } from 'rxjs';

import { MediaSlotCardComponent } from './media-slot-card.component';
import { MediaSlotInfo, mediaFileProblem, mediaImageWarnings, mediaScaledSize } from './media-slots.models';
import { MediaUploadTracker } from './media-upload-tracker.service';
import { UploadProgressEvent } from '../../../core/services/data-handler.service';
import { MediaPayload } from '../../../public/media/media.models';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';
import { environment } from '../../../../environments/environment';

const STORAGE = environment.public_storage_url;

/** A slot of the home page. */
const slot = (patch: Partial<MediaSlotInfo> = {}): MediaSlotInfo => ({
  key: 'home.hero', type: 'image', page: 'home', width: 1600, height: 971, max_kb: 10240,
  default: 'assets/images/home/hero.webp', media: null, ...patch,
});

/** A stored image. */
const stored: MediaPayload = {
  type: 'image', path: 'media/web/home-hero-a-1600.webp', variants: [{ width: 1600, path: 'media/web/home-hero-a-1600.webp' }],
  poster_path: null, width: 1600, height: 971, size_bytes: 1000, updated_at: '2026-12-01T09:00:00Z',
};

/** A file of the given type and size. */
const file = (type: string, bytes = 10, name = 'x.bin'): File => new File([new Uint8Array(bytes)], name, { type });

/** A real PNG of a size (the card reads its size in the browser before the upload). */
async function png(width: number, height: number): Promise<File> {
  const canvas = new OffscreenCanvas(width, height);
  canvas.getContext('2d')!.fillRect(0, 0, 1, 1);
  const blob = await canvas.convertToBlob({ type: 'image/png' });
  return new File([blob], 'photo.png', { type: 'image/png' });
}

describe('MediaSlotCardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<MediaSlotCardComponent>;
  let component: MediaSlotCardComponent;
  let emitted: Array<MediaPayload | null>;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [MediaSlotCardComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(MediaSlotCardComponent);
    component = fixture.componentInstance;
    component.module = 'web';
    component.labelSection = 'edit-website';
    component.slot = slot();
    component.canUpdate = true;
    emitted = [];
    component.changed.subscribe(m => emitted.push(m));
  });

  /** Simulates choosing a file in one of the inputs (resolves after the checks of the card). */
  const choose = (f: File, kind: 'image' | 'video' | 'poster') =>
    component.onFile({ target: { files: [f], value: 'C:\\fake' } } as unknown as Event, kind);

  /**
   * @description Without an upload the card previews the default with the "default" state, the
   *   recommended size and the formats; the name falls back to the key without a label.
   * @input slot home.hero without media.
   * @output img /assets/images/home/hero.webp; state status_default; hints; upload button; no reset.
   */
  it('previews the default file', () => {
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('img')?.getAttribute('src')).toBe('/assets/images/home/hero.webp');
    expect(el.querySelector('.ms-state')?.textContent?.trim()).toBe('media-slots.status_default');
    expect(component.name).toBe('home.hero');
    ctx.i18n.findValue.and.callFake((path: string) => (path === 'edit-website.media_slot_home_hero' ? 'Snímek v úvodu' : null));
    expect(component.name).toBe('Snímek v úvodu');
    ctx.i18n.findValue.and.returnValue(null);
    expect(component.formatsText).toBe('media-slots.formats_image');
    expect(el.textContent).toContain('media-slots.upload_image');
    expect(el.querySelector('.ms-btn--ghost')).toBeNull();
  });

  /**
   * @description A stored image is previewed from the storage with the "custom" state, the date of
   *   the upload and the reset button; read-only shows no button at all.
   * @input slot with media; then canUpdate false.
   * @output storage URL; status_custom; updated line; replace + reset; then no .ms-actions.
   */
  it('previews a stored image and hides the actions when read-only', () => {
    component.slot = slot({ media: stored });
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('img')?.getAttribute('src')).toBe(`${STORAGE}/media/web/home-hero-a-1600.webp`);
    expect(el.querySelector('.ms-state--own')).not.toBeNull();
    expect(el.textContent).toContain('media-slots.updated');
    expect(el.textContent).toContain('media-slots.replace_image');
    expect(el.querySelector('.ms-btn--ghost')).not.toBeNull();

    fixture.componentRef.setInput('canUpdate', false);
    fixture.detectChanges();
    expect(el.querySelector('.ms-actions')).toBeNull();
  });

  /**
   * @description A file of a wrong type (SVG) or over the limit is refused before sending.
   * @input image/svg+xml; a PNG of 65 MB (an image may have 64 MB - scaled down before the
   *   upload); files without a type (extension decides).
   * @output alert error_type_image, then error_size; no upload; .webm / .webp fine, .exe refused.
   */
  it('refuses a wrong type or a too big file without sending it', async () => {
    await choose(file('image/svg+xml', 10, 'x.svg'), 'image');
    expect(ctx.alert.open).toHaveBeenCalledWith('media-slots.error_title', 'media-slots.error_type_image', 'warning');
    await choose(file('image/png', 65 * 1024 * 1024), 'image');
    expect(ctx.alert.open).toHaveBeenCalledWith('media-slots.error_title', 'media-slots.error_size', 'warning');
    expect(ctx.dataHandler.uploadWithProgress).not.toHaveBeenCalled();
    expect(mediaFileProblem(file('video/webm'), 'video', 20480)).toBeNull();
    expect(mediaFileProblem(file('video/quicktime'), 'video', 20480)).toBe('type');
    // a system that reports no type: the extension decides (the API checks the content)
    expect(mediaFileProblem(file('', 10, 'clip.WEBM'), 'video', 20480)).toBeNull();
    expect(mediaFileProblem(file('', 10, 'photo.webp'), 'poster', 5120)).toBeNull();
    expect(mediaFileProblem(file('', 10, 'tool.exe'), 'image', 10240)).toBe('type');
  });

  /**
   * @description An image is read in the browser, uploaded to media/{module}/{key} as "file" with
   *   its progress (the button shows %, a progress bar, MediaUploadTracker counts it), and the new
   *   medium is emitted at the end.
   * @input a PNG 1600×971 (fits the slot); progress 40 %, then the answer {media}.
   * @output uploadWithProgress('media/web/home.hero', FormData file); "busy 40 %", bar 40 %,
   *   tracker 1; then changed(stored), not busy, tracker 0, no confirmation asked.
   */
  it('uploads an image with its progress and emits the new medium', async () => {
    const answer = new Subject<UploadProgressEvent<{ media: MediaPayload }>>();
    ctx.dataHandler.uploadWithProgress.and.returnValue(answer as any);
    const tracker = TestBed.inject(MediaUploadTracker);
    await choose(await png(1600, 971), 'image');

    const [url, form] = ctx.dataHandler.uploadWithProgress.calls.mostRecent().args as [string, FormData];
    expect(url).toBe('media/web/home.hero');
    expect(form.get('file')).toEqual(jasmine.any(File));
    answer.next({ progress: 40 });
    fixture.detectChanges();
    expect(component.busyText).toBe('media-slots.busy 40 %');
    expect((fixture.nativeElement.querySelector('.ms-progress-bar') as HTMLElement).style.width).toBe('40%');
    expect(tracker.active()).toBe(1);

    answer.next({ done: { media: stored } });
    expect(emitted).toEqual([stored]);
    expect(component.busy).toBeFalse();
    expect(component.progress).toBeNull();
    expect(tracker.active()).toBe(0);
    expect(ctx.confirm.open).not.toHaveBeenCalled();
  });

  /**
   * @description An image that would look poor asks first: smaller than 75 % of the place and of
   *   another shape → one confirmation with both reasons; cancelled nothing is sent, confirmed it
   *   is uploaded. Over the limits of the API (8001 px) or not decodable → refused at once.
   * @input PNG 400×400 into the 1600×971 hero (confirm false, then true); PNG 16385×2 (over the
   *   side a browser canvas takes); a broken "PNG".
   * @output confirm(warn_title, "warn_small warn_shape"); no upload, then one; alerts
   *   error_dimensions and error_type_image; still one upload.
   * @note The browser decodes four real images here (one 16385 px wide); on a busy runner that
   *   once took over the 5 s limit - the time limit is raised as a margin.
   */
  it('asks about a small or differently shaped image and refuses an oversized one', async () => {
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await choose(await png(400, 400), 'image');
    expect(ctx.confirm.open).toHaveBeenCalledWith('media-slots.warn_title', 'media-slots.warn_small media-slots.warn_shape',
      { confirm: 'media-slots.warn_confirm', cancel: 'media-slots.cancel' });
    expect(ctx.dataHandler.uploadWithProgress).not.toHaveBeenCalled();

    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await choose(await png(400, 400), 'image');
    expect(ctx.dataHandler.uploadWithProgress).toHaveBeenCalledTimes(1);

    await choose(await png(16385, 2), 'image');
    expect(ctx.alert.open).toHaveBeenCalledWith('media-slots.error_title', 'media-slots.error_dimensions', 'warning');
    await choose(file('image/png', 64, 'broken.png'), 'image');
    expect(ctx.alert.open).toHaveBeenCalledWith('media-slots.error_title', 'media-slots.error_type_image', 'warning');
    expect(ctx.dataHandler.uploadWithProgress).toHaveBeenCalledTimes(1);
    expect(mediaImageWarnings({ width: 1300, height: 790 }, 1600, 971)).toEqual([]);
  }, 20_000);

  /**
   * @description A large image is scaled down in the browser before the upload to what the page
   *   needs - the widest width of the slot - and sent as a WebP; an image that already fits goes as
   *   it is. The target keeps the whole place covered: a panorama for a tall place is scaled by its
   *   height.
   * @note Small images on purpose (the rule does not depend on the size): encoding a 4K picture to
   *   WebP in a headless browser without a GPU took over the 5 s limit on the CI runner and then
   *   blocked the browser until Karma disconnected it - the time limit is raised as a margin.
   * @input A slot 400×243 with max_width 600: PNG 960×583; PNG 400×243; mediaScaledSize of a
   *   8000×2000 panorama for a 780×1040 place (max 780); a 4000×1000 one.
   * @output uploaded image/webp 600×365 (covers the 600 × 364.5 place); the 400×243 PNG unchanged;
   *   panorama 4160×1040; the smaller one unchanged (never scaled up).
   */
  it('scales a large image down in the browser before the upload', async () => {
    component.slot = slot({ width: 400, height: 243, max_width: 600 });
    ctx.dataHandler.uploadWithProgress.and.returnValue(of({ done: { media: stored } }) as any);
    await choose(await png(960, 583), 'image');
    const sent = (ctx.dataHandler.uploadWithProgress.calls.mostRecent().args[1] as FormData).get('file') as File;
    expect(sent.type).toBe('image/webp');
    const bitmap = await createImageBitmap(sent);
    expect([bitmap.width, bitmap.height]).toEqual([600, 365]); // covers the 600 × 364.5 place

    const fits = await png(400, 243);
    await choose(fits, 'image');
    expect((ctx.dataHandler.uploadWithProgress.calls.mostRecent().args[1] as FormData).get('file')).toBe(fits);
    expect(mediaScaledSize({ width: 8000, height: 2000 }, { width: 780, height: 1040, maxWidth: 780 })).toEqual({ width: 4160, height: 1040 });
    expect(mediaScaledSize({ width: 4000, height: 1000 }, { width: 780, height: 1040, maxWidth: 780 })).toEqual({ width: 4000, height: 1000 }); // never scaled up
    expect(ctx.confirm.open).toHaveBeenCalledTimes(0);
  }, 20_000);

  /**
   * @description A lossless slot (screenshots) scales a large image down as a PNG - never a lossy
   *   WebP that would blur its text before the server stores it lossless.
   * @input A slot 400×243, max_width 600, lossless: PNG 960×583.
   * @output uploaded image/png 600×365, name *.png.
   */
  it('keeps a scaled image lossless for a lossless slot', async () => {
    component.slot = slot({ width: 400, height: 243, max_width: 600, lossless: true });
    ctx.dataHandler.uploadWithProgress.and.returnValue(of({ done: { media: stored } }) as any);
    await choose(await png(960, 583), 'image');
    const sent = (ctx.dataHandler.uploadWithProgress.calls.mostRecent().args[1] as FormData).get('file') as File;
    expect(sent.type).toBe('image/png');
    expect(sent.name).toMatch(/\.png$/);
    const bitmap = await createImageBitmap(sent);
    expect([bitmap.width, bitmap.height]).toEqual([600, 365]);
  }, 20_000);

  /**
   * @description A video slot: the poster of a stored video goes as "poster" (read as an image
   *   first); the preview plays the stored video with its poster in the 16:9 frame; the note says
   *   the metadata of a video is removed. Without a video and a default the state is "no video".
   * @input video slot with a stored video; a PNG poster 1280×720; render; then the empty slot.
   * @output FormData 'poster' only; <video> with storage src / poster; frame aspect 1280 / 720;
   *   video_note; state status_empty and the reset text of an empty slot.
   */
  it('uploads the poster of a stored video and describes an empty video slot', async () => {
    const video: MediaPayload = { type: 'video', path: 'media/web/demo.mp4', variants: [], poster_path: 'media/web/demo.webp', width: 1280, height: 720 };
    component.slot = slot({ key: 'home.demo_video', type: 'video', width: 1280, height: 720, default: null, max_kb: 20480, media: video });
    ctx.dataHandler.uploadWithProgress.and.returnValue(of({ done: { media: video } }) as any);
    await choose(await png(1280, 720), 'poster');
    const [url, form] = ctx.dataHandler.uploadWithProgress.calls.mostRecent().args as [string, FormData];
    expect(url).toBe('media/web/home.demo_video');
    expect(form.get('poster')).toEqual(jasmine.any(File));
    expect(form.get('file')).toBeNull();

    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const player = el.querySelector('video') as HTMLVideoElement;
    expect(player.getAttribute('src')).toBe(`${STORAGE}/media/web/demo.mp4`);
    expect(player.getAttribute('poster')).toBe(`${STORAGE}/media/web/demo.webp`);
    expect((el.querySelector('.ms-frame') as HTMLElement).style.aspectRatio).toBe('1280 / 720');
    expect(el.textContent).toContain('media-slots.video_note');

    fixture.componentRef.setInput('slot', { ...component.slot, media: null });
    fixture.detectChanges();
    expect(el.querySelector('.ms-state')?.textContent?.trim()).toBe('media-slots.status_empty');
  });

  /**
   * @description The preview crops like the page: the hero keeps its top (crop 'top'), other
   *   places their centre.
   * @input hero with crop top; then crop center.
   * @output object-position "center top", then "center center".
   */
  it('previews the crop of the page', () => {
    component.slot = slot({ crop: 'top' });
    fixture.detectChanges();
    const img = () => fixture.nativeElement.querySelector('.ms-preview-media') as HTMLImageElement;
    expect(img().style.objectPosition).toBe('center top');
    fixture.componentRef.setInput('slot', slot({ crop: 'center' }));
    fixture.detectChanges();
    expect(img().style.objectPosition).toBe('center center');
  });

  /**
   * @description Leaving the page during an upload aborts it (the card is destroyed): the request
   *   is unsubscribed and MediaUploadTracker no longer counts it.
   * @input upload in progress (a Subject that never answers); destroy the card.
   * @output observed before, not after; tracker 0.
   */
  it('aborts a running upload when the card goes away', async () => {
    const answer = new Subject<UploadProgressEvent<{ media: MediaPayload }>>();
    ctx.dataHandler.uploadWithProgress.and.returnValue(answer as any);
    await choose(await png(1600, 971), 'image');
    expect(answer.observed).toBeTrue();
    fixture.destroy();
    expect(answer.observed).toBeFalse();
    expect(TestBed.inject(MediaUploadTracker).active()).toBe(0);
  });

  /**
   * @description The reset asks first; cancelled nothing happens, confirmed the medium is deleted
   *   and null is emitted (the default is shown again).
   * @input slot with media; confirm false, then true.
   * @output no delete; then delete('media/web/home.hero') and changed(null).
   */
  it('resets to the default after a confirmation', fakeAsync(() => {
    component.slot = slot({ media: stored });
    ctx.dataHandler.delete.and.returnValue(of({ media: null }) as any);
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    void component.reset();
    flush();
    expect(ctx.dataHandler.delete).not.toHaveBeenCalled();

    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    void component.reset();
    flush();
    expect(ctx.dataHandler.delete).toHaveBeenCalledWith('media/web/home.hero');
    expect(ctx.confirm.open.calls.mostRecent().args[1]).toBe('media-slots.reset_confirm_message');
    expect(emitted).toEqual([null]);
  }));
});
