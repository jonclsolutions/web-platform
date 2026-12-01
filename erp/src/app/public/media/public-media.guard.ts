/**
 * @file public-media.guard.ts
 * @path src/app/public/media/public-media.guard.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Route guard of the public pages of an application with media slots: before the
 *   first page renders it waits for the stored media of the application (PublicMediaService,
 *   at most READY_TIMEOUT_MS, in parallel with the other guards of the route). The images then
 *   start with the uploaded file - the default file is not downloaded and does not flash first.
 *   The guard never refuses: a slow or failed answer lets the page render with its defaults.
 * @usage `canActivateChild: [webMaintenanceGuard, publicMediaGuard('web')]`
 * @dependencies PublicMediaService
 */

import { inject } from '@angular/core';
import { CanActivateChildFn } from '@angular/router';
import { PublicMediaService } from './public-media.service';

/**
 * @description Guard waiting for the media of an application (see the file header).
 * @param module Application id (`web`).
 * @returns CanActivateChildFn emitting true.
 */
export function publicMediaGuard(module: string): CanActivateChildFn {
  return () => inject(PublicMediaService).whenReady(module);
}
