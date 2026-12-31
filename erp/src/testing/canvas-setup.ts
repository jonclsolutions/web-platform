/**
 * @file canvas-setup.ts
 * @path src/testing/canvas-setup.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Setup of the test browser (polyfill of the target "test" in angular.json, never in the application):
 *   HTMLCanvasElement.toBlob encodes at once. Chrome encodes only in the idle time of the page; on a busy runner it
 *   waits a second or more for every picture, so tests that draw pictures ran out of their 5 s (release v2026.12.4).
 * @note The callback still comes asynchronously and in the zone of the test; the bytes are the same encoder's.
 * @dependencies none
 */

HTMLCanvasElement.prototype.toBlob = function (this: HTMLCanvasElement, callback: BlobCallback, type?: string, quality?: number): void {
  const [head, data] = this.toDataURL(type, quality).split(',');
  // A canvas without a size has no picture ("data:,") - toBlob gives null then.
  const blob = data ? new Blob([Uint8Array.from(atob(data), c => c.charCodeAt(0))], { type: head.slice('data:'.length, head.indexOf(';')) }) : null;
  void Promise.resolve().then(() => callback(blob));
};
