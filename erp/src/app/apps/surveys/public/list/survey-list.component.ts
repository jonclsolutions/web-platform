/**
 * @file survey-list.component.ts
 * @path src/app/apps/surveys/public/list/survey-list.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The list of the open public surveys (/<language>/survey): a card per survey with
 *   its introduction, the number of the questions and the closing date, a button to fill it in;
 *   an empty list says so; an error offers a retry. A survey with the secret link only is never
 *   here.
 * @dependencies BasePublicComponent (texts `list` of the module surveys), SurveysPublicService.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Subject, catchError, merge, of, switchMap, takeUntil, tap } from 'rxjs';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { SurveysPublicService } from '../surveys-public.service';
import { PublicSurveySummary, fillText, formatMoment, pluralText } from '../surveys-public.models';

@Component({
  selector: 'app-survey-list',
  standalone: true,
  imports: [RouterLink],
  templateUrl: './survey-list.component.html',
  styleUrls: ['../survey-theme.css', './survey-list.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyListComponent extends BasePublicComponent {
  protected readonly translationKey = 'list';
  private readonly surveys = inject(SurveysPublicService);
  private readonly reload$ = new Subject<void>();

  /** The surveys (null while loading). */
  items: PublicSurveySummary[] | null = null;
  failed = false;

  /** @description Loads the list (again on a change of the language and on a retry). */
  protected override onInit(): void {
    merge(this.currentLanguage$, this.reload$).pipe(
      switchMap(() => this.load()),
      takeUntil(this.destroy$),
    ).subscribe();
  }

  /** @description Loads the surveys. */
  private load() {
    this.failed = false;
    this.cdr.markForCheck();
    return this.surveys.list().pipe(
      tap(items => {
        this.items = items;
        this.cdr.markForCheck();
      }),
      catchError(() => {
        this.failed = true;
        this.items = this.items ?? [];
        this.cdr.markForCheck();
        return of(null);
      }),
    );
  }

  /** @description Tries again. */
  retry(): void {
    this.reload$.next();
  }

  /**
   * @description "1 otázka", "3 otázky", "8 otázek" (the plural form of the language).
   * @param survey The survey.
   */
  questions(survey: PublicSurveySummary): string {
    return pluralText(this.t, 'questions', survey.questions, this.localizationService.getCurrentLanguage());
  }

  /**
   * @description "Otevřený do …" ('' without a closing date).
   * @param survey The survey.
   */
  closes(survey: PublicSurveySummary): string {
    const when = formatMoment(survey.closes_at, this.localizationService.getCurrentLanguage());
    return when ? fillText(this.t?.closes, { date: when }) : '';
  }
}
