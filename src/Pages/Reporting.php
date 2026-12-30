<?php

namespace Tapp\FilamentLms\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Facades\Excel;
use Tapp\FilamentLms\Exports\CourseEvaluationEntriesExport;
use Tapp\FilamentLms\Exports\CourseProgressExport;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\CourseProgressReportRow;
use Tapp\FilamentLms\Services\CourseProgressQueryService;
use Tapp\FilamentLms\Services\TestAttemptHistory;

class Reporting extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected string $view = 'filament-lms::pages.reporting';

    protected static ?string $title = 'Reports';

    protected ?string $heading = 'Course Completion Reports';

    protected ?string $subheading = 'Track which users have completed courses and when they were completed.';

    protected static ?string $navigationLabel = 'Reporting';

    protected static ?string $slug = 'reporting';

    protected static string|\UnitEnum|null $navigationGroup = 'LMS';

    public static function canAccess(): bool
    {
        return Auth::check() && Gate::allows('viewLmsReporting');
    }

    public function getTableRecordKey(Model|array $record): string
    {
        if ($record instanceof Model) {
            $key = $record->getKey();
        }

        // For array records, create a unique composite key from user_id and course_id
        return $key ?? "user_{$record['user_id']}_course_{$record['course_id']}";
    }

    public function table(Table $table): Table
    {
        $rawQuery = CourseProgressQueryService::buildQuery();
        $query = CourseProgressReportRow::query()->fromSub($rawQuery, 'report');
        $singleName = CourseProgressQueryService::reportUsesSingleNameColumn();

        $nameColumns = $singleName
            ? [
                TextColumn::make('user_first_name')
                    ->label('Name')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return CourseProgressQueryService::sortByFirstName($query, $direction);
                    }),
            ]
            : [
                TextColumn::make('user_first_name')
                    ->label('First Name')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return CourseProgressQueryService::sortByFirstName($query, $direction);
                    }),
                TextColumn::make('user_last_name')
                    ->label('Last Name')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return CourseProgressQueryService::sortByLastName($query, $direction);
                    }),
            ];

        return $table
            ->query($query)
            ->columns(array_merge(
                $nameColumns,
                [
                    TextColumn::make('user_email')
                        ->label('User Email')
                        ->sortable(query: function (Builder $query, string $direction): Builder {
                            return CourseProgressQueryService::sortByEmail($query, $direction);
                        }),

                    TextColumn::make('course_name')
                        ->label('Course')
                        ->sortable(query: function (Builder $query, string $direction): Builder {
                            return CourseProgressQueryService::sortByCourseName($query, $direction);
                        }),

                    TextColumn::make('status')
                        ->label('Status')
                        ->badge()
                        ->color(function (string $state): string {
                            if ($state === 'Completed') {
                                return 'success';
                            }
                            if ($state === 'In Progress') {
                                return 'warning';
                            }

                            return 'gray';
                        })
                        ->sortable(query: function (Builder $query, string $direction): Builder {
                            return CourseProgressQueryService::sortByStatus($query, $direction);
                        }),

                    TextColumn::make('steps_completed')
                        ->label('Progress')
                        ->formatStateUsing(fn ($record) => "{$record['steps_completed']} / {$record['total_steps']}")
                        ->sortable(query: function (Builder $query, string $direction): Builder {
                            return CourseProgressQueryService::sortByStepsCompleted($query, $direction);
                        }),

                    TextColumn::make('started_at')
                        ->label('Date Started')
                        ->date()
                        ->sortable(query: function (Builder $query, string $direction): Builder {
                            return CourseProgressQueryService::sortByStartedAt($query, $direction);
                        }),

                    TextColumn::make('completed_at')
                        ->label('Date Completed')
                        ->date()
                        ->sortable(query: function (Builder $query, string $direction): Builder {
                            return CourseProgressQueryService::sortByCompletedAt($query, $direction);
                        }),
                ]))
            ->filters([
                Filter::make('date_range')
                    ->form([
                        DatePicker::make('completed_from')
                            ->label('Completed From'),
                        DatePicker::make('completed_until')
                            ->label('Completed Until'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['completed_from'],
                                fn (Builder $q, $date): Builder => $q->whereDate('completed_at', '>=', $date),
                            )
                            ->when(
                                $data['completed_until'],
                                fn (Builder $q, $date): Builder => $q->whereDate('completed_at', '<=', $date),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['completed_from'] ?? null) {
                            $indicators['completed_from'] = 'Completed from '.Carbon::parse($data['completed_from'])->toFormattedDateString();
                        }

                        if ($data['completed_until'] ?? null) {
                            $indicators['completed_until'] = 'Completed until '.Carbon::parse($data['completed_until'])->toFormattedDateString();
                        }

                        return $indicators;
                    }),

                SelectFilter::make('status')
                    ->options([
                        'Completed' => 'Completed',
                        'In Progress' => 'In Progress',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when($data['value'], function (Builder $q, $status): Builder {
                            return $status === 'Completed'
                                ? $q->whereNotNull('completed_at')
                                : $q->whereNull('completed_at');
                        });
                    }),

                SelectFilter::make('course_id')
                    ->label('Course')
                    ->options(fn () => Course::pluck('name', 'id')->toArray())
                    ->attribute('course_id'),

                SelectFilter::make('user_id')
                    ->label('User')
                    ->options(fn (): array => CourseProgressQueryService::reportUserFilterOptions())
                    ->searchable()
                    ->attribute('user_id'),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->recordActions([
                Action::make('testAttempts')
                    ->label('Test attempts')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->visible(fn (Model|array $record): bool => $this->learnerHasTestAttempts($record))
                    ->authorize(fn (): bool => static::canAccess())
                    ->modalHeading('Test attempts')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->schema(fn (Model|array $record): array => $this->testAttemptsSchema($record)),
            ])
            ->headerActions([
                Action::make('export')
                    ->label('Export')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(fn () => Excel::download(
                        new CourseProgressExport($this->filteredReportQuery($table)),
                        'course-progress-'.now()->format('Y-m-d').'.xlsx',
                    )),
                Action::make('exportEvaluations')
                    ->label('Export evaluation answers')
                    ->icon('heroicon-o-clipboard-document-list')
                    ->action(fn () => Excel::download(
                        new CourseEvaluationEntriesExport($this->filteredReportQuery($table)),
                        'evaluation-answers-'.now()->format('Y-m-d').'.xlsx',
                    )),
                Action::make('exportFormEntries')
                    ->label('Export course answers')
                    ->icon('heroicon-o-document-text')
                    ->action(fn () => Excel::download(
                        new CourseEvaluationEntriesExport($this->filteredReportQuery($table), evaluationsOnly: false),
                        'course-answers-'.now()->format('Y-m-d').'.xlsx',
                    )),
            ]);
    }

    /**
     * Report query with the filters currently selected on the table.
     */
    protected function filteredReportQuery(Table $table): Builder
    {
        $query = $table->getQuery();

        foreach ($table->getFilters() as $filter) {
            $state = $filter->getState();

            if (! empty($state) && $query !== null) {
                $filter->apply($query, $state);
            }
        }

        return $query;
    }

    private function learnerHasTestAttempts(Model|array $record): bool
    {
        if (! static::canAccess()) {
            return false;
        }

        return app(TestAttemptHistory::class)->learnerHasAttempts(
            (int) data_get($record, 'user_id'),
            (int) data_get($record, 'course_id'),
        );
    }

    /**
     * @return array<int, RepeatableEntry>
     */
    private function testAttemptsSchema(Model|array $record): array
    {
        abort_unless(static::canAccess(), 403);

        $attempts = app(TestAttemptHistory::class)->forLearnerCourse(
            (int) data_get($record, 'user_id'),
            (int) data_get($record, 'course_id'),
        );

        return [
            RepeatableEntry::make('attempts')
                ->hiddenLabel()
                ->state(array_map(function (array $attempt): array {
                    return [
                        'test' => $attempt['test'],
                        'attempt_number' => $attempt['attempt_number'],
                        'submitted_at' => $attempt['submitted_at'],
                        'score' => $attempt['score'] === null ? '—' : rtrim(rtrim(number_format($attempt['score'], 2, '.', ''), '0'), '.').'%',
                        'required_score' => $attempt['required_test_percentage'] === null ? '—' : $attempt['required_test_percentage'].'%',
                        'result' => $attempt['passed'] ? 'Passed' : 'Failed',
                        'answers' => array_map(fn (array $answer): array => [
                            'question' => $answer['question'],
                            'answer' => $answer['answer'],
                            'grade' => $answer['correct'] === null ? 'Ungraded' : ($answer['correct'] ? 'Correct' : 'Incorrect'),
                        ], $attempt['answers']),
                    ];
                }, $attempts))
                ->schema([
                    TextEntry::make('test')->label('Test'),
                    TextEntry::make('attempt_number')->label('Attempt'),
                    TextEntry::make('submitted_at')->label('Submitted'),
                    TextEntry::make('score')->label('Score'),
                    TextEntry::make('required_score')->label('Required score'),
                    TextEntry::make('result')
                        ->label('Result')
                        ->badge()
                        ->color(fn (?string $state): string => $state === 'Passed' ? 'success' : 'danger'),
                    RepeatableEntry::make('answers')
                        ->label('Graded answers')
                        ->schema([
                            TextEntry::make('question')->label('Question'),
                            TextEntry::make('answer')->label('Answer'),
                            TextEntry::make('grade')->label('Grade'),
                        ])
                        ->columns(3)
                        ->columnSpanFull(),
                ])
                ->columns(3),
        ];
    }
}
