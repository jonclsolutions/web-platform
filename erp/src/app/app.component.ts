/**
 * @file app.component.ts
 * @path src/app/app.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Root component of the application, serving as the main entry point for the component tree.
 * @dependencies
 * - AuthService: Used to verify the authentication state upon application initialization.
 * - PublicDataService: Used to read the cached global settings (populated by
 *   AppBootstrapService at startup) and resolve dynamic assets.
 * - ApplicationRef: Used to detect when the app (including lazy-loaded route chunks and
 *   any in-flight HTTP requests) has become fully stable, to hide the static index.html loader.
 */

import { Component, OnInit, ApplicationRef, inject } from '@angular/core';
import { RouterOutlet } from '@angular/router';
import { first } from 'rxjs/operators';
import { AuthService } from './core/auth/auth.service';
import { AlertDialogService } from './core/services/alert-dialog.service';
import { PublicDataService } from './shared/services/public-data.service';

/**
 * @description The root entry point of the application. It acts as the container for all routed views.
 * @usage Bootstrap entry point for the Angular application.
 * @note This component triggers authentication checks, handles global UI configurations like
 * dynamic favicon updates, and hides the static index.html loading spinner once the app is stable.
 */
@Component({
  selector: 'app-root',
  standalone: true,
  imports: [RouterOutlet],
  templateUrl: './app.component.html',
  styleUrls: ['./app.component.css']
})
export class AppComponent implements OnInit {
  private appRef = inject(ApplicationRef);
  private readonly alerts = inject(AlertDialogService);

  constructor(
    private authService: AuthService,
    private publicDataService: PublicDataService
  ) {}

  /**
   * @description Initializes authentication and global site configurations.
   */
  ngOnInit(): void {
    this.authService.checkAuth().subscribe();

    // Read from the cache populated by AppBootstrapService at startup instead of
    // firing a duplicate HTTP request here.
    this.publicDataService.siteSettingsValue$.subscribe(res => {
      if (res?.settings?.logo_path) {
        const url = this.publicDataService.getStorageUrl(res.settings.logo_path);
        this.updateFavicon(url);
      }
    });

    this.hideInitialLoaderWhenStable();
  }

  /**
   * @description Waits for the very first moment NgZone has no pending macro/microtasks
   * (initial CD cycle, lazy route chunk import, checkAuth() HTTP call above resolved),
   * then fades out and removes the static `#initial-loader` element from index.html.
   * Falls back to a no-op if the element is already gone (defensive - should
   * never happen in normal flow, but harmless if it does).
   */
  private hideInitialLoaderWhenStable(): void {
    this.appRef.isStable
      .pipe(first(isStable => isStable))
      .subscribe(() => {
        this.alerts.preload().catch(() => undefined);
        const loader = document.getElementById('initial-loader');
        if (!loader) return;

        loader.classList.add('fade-out');
        loader.addEventListener('transitionend', () => loader.remove(), { once: true });
      });
  }

  /**
   * @description Dynamically updates the favicon in the document head.
   * @param url The fully qualified URL to the new logo asset.
   */
  private updateFavicon(url: string): void {
    const link: HTMLLinkElement = document.querySelector('#dynamic-favicon') ||
      document.createElement('link');
    link.id = 'dynamic-favicon';
    link.rel = 'icon';
    link.href = url;
    document.head.appendChild(link);
  }
}
