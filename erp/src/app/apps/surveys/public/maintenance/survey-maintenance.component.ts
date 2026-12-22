/**
 * @file survey-maintenance.component.ts
 * @path src/app/apps/surveys/public/maintenance/survey-maintenance.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Maintenance page of the surveys (/<language>/survey/maintenance) - the shared page
 *   of BaseMaintenanceComponent with the texts `surveys_maintenance` of the module `surveys`. Once
 *   the surveys are on again it returns to the page the visitor came from (`?return=` - only an
 *   address of the surveys, e.g. the secret link of a survey), otherwise to the list.
 * @dependencies BaseMaintenanceComponent, MaintenanceShellComponent, isSurveyReturnPath.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { Observable, map } from 'rxjs';
import { BaseMaintenanceComponent, MaintenanceStatus } from '../../../../public/shared/maintenance/base-maintenance.component';
import { MaintenanceShellComponent } from '../../../../shared/components/maintenance-shell/maintenance-shell.component';
import { SURVEYS_STATUS_ENDPOINT, isSurveyReturnPath } from '../surveys-public.service';
import { PublicSurveysStatus } from '../surveys-public.models';

@Component({
  selector: 'app-survey-maintenance',
  standalone: true,
  imports: [MaintenanceShellComponent],
  templateUrl: '../../../../public/shared/maintenance/maintenance-page.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyMaintenanceComponent extends BaseMaintenanceComponent {
  protected readonly translationKey = 'surveys_maintenance';
  protected override readonly translationModule = 'surveys';
  private readonly activatedRoute = inject(ActivatedRoute);

  /** @description Where to go once the surveys are on: the page of `?return=` or the list. */
  protected get activeUrl(): string {
    const back = this.activatedRoute.snapshot.queryParamMap.get('return');
    return isSurveyReturnPath(back) ? back : '/survey';
  }

  /** @description Status of the surveys: on, and the text of the administration while off. */
  protected sectionStatus(): Observable<MaintenanceStatus> {
    return this.publicDataService.getFresh<PublicSurveysStatus>(SURVEYS_STATUS_ENDPOINT)
      .pipe(map(res => ({ active: !!res?.is_surveys_active, message: res?.maintenance_message ?? null })));
  }
}
