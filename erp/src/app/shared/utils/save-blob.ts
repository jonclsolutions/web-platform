/**
 * @file save-blob.ts
 * @path src/app/shared/utils/save-blob.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Saves a file loaded by the application to the computer of the user.
 * @dependencies none
 */

/**
 * @description Offers the content as a download.
 * @param blob Content.
 * @param name File name.
 */
export function saveBlob(blob: Blob, name: string): void {
  const link = document.createElement('a');
  link.href = URL.createObjectURL(blob);
  link.download = name;
  link.click();
  // Some browsers read the address only after the click has ended.
  setTimeout(() => URL.revokeObjectURL(link.href), 10_000);
}
