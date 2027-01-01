<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsTooBig;
use Tapp\FilamentLms\Livewire\CourseCurriculum;
use Tapp\FilamentLms\Models\Course;
use Tapp\FilamentLms\Models\Document;
use Tapp\FilamentLms\Models\Lesson;
use Tapp\FilamentLms\Models\Step;
use Tapp\FilamentLms\Resources\DocumentResource\Pages\CreateDocument;
use Tapp\FilamentLms\Support\MediaLibraryUpload;
use Tapp\FilamentLms\Tests\TestUser;

function documentUploadAdmin(): TestUser
{
    return TestUser::query()->create([
        'name' => 'Document Admin',
        'email' => 'document-admin-'.uniqid().'@example.com',
        'password' => 'password',
    ]);
}

/**
 * Livewire reports fake upload size from metadata, but Spatie reads the stored
 * bytes. Give the file real content so media attach can throw FileIsTooBig.
 */
function documentUploadFile(string $name, int $bytes): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, str_repeat('a', $bytes));
}

/**
 * Let form validation pass, then drop the media-library byte limit so the
 * attach that runs after insert throws FileIsTooBig.
 *
 * @return object{inserted: bool}
 */
function failMediaAttachAfterDocumentInsert(): object
{
    $state = (object) ['inserted' => false];

    Document::created(function () use ($state): void {
        $state->inserted = true;
        config(['media-library.max_file_size' => 1]);
    });

    return $state;
}

beforeEach(function (): void {
    Storage::fake('local');

    config([
        'filament-lms.user_model' => TestUser::class,
        'auth.providers.users.model' => TestUser::class,
        'media-library.disk_name' => 'local',
        'media-library.max_file_size' => 10 * 1024,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    test()->actingAs(documentUploadAdmin());
});

afterEach(function (): void {
    Document::flushEventListeners();
});

it('reads the media library max file size at runtime', function (): void {
    config(['media-library.max_file_size' => 10 * 1024]);

    expect(MediaLibraryUpload::maxSizeInKilobytes())->toBe(10);

    config(['media-library.max_file_size' => 25 * 1024]);

    expect(MediaLibraryUpload::maxSizeInKilobytes())->toBe(25);
});

it('rejects a document upload over the configured media library limit and does not create a record', function (): void {
    $file = UploadedFile::fake()->create('oversized-handbook.pdf', 11, 'application/pdf');

    Livewire::test(CreateDocument::class)
        ->fillForm([
            'name' => 'Oversized handbook',
            'file' => $file,
        ])
        ->call('create')
        ->assertHasFormErrors(['file']);

    expect(Document::query()->count())->toBe(0);
});

it('creates a document when the uploaded file is within the configured media library limit', function (): void {
    $file = documentUploadFile('handbook.pdf', 5 * 1024);

    Livewire::test(CreateDocument::class)
        ->fillForm([
            'name' => 'Staff handbook',
            'file' => $file,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $document = Document::query()->where('name', 'Staff handbook')->first();

    expect($document)->not->toBeNull()
        ->and($document?->getFirstMedia())->not->toBeNull()
        ->and($document?->getFirstMedia()?->size)->toBe(5 * 1024);
});

it('honors a raised media library max file size on the document create page', function (): void {
    config(['media-library.max_file_size' => 20 * 1024]);

    $file = documentUploadFile('raised-limit-handbook.pdf', 15 * 1024);

    Livewire::test(CreateDocument::class)
        ->fillForm([
            'name' => 'Raised limit handbook',
            'file' => $file,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Document::query()->where('name', 'Raised limit handbook')->exists())->toBeTrue();
});

it('rolls back the document insert when media attach fails after validation', function (): void {
    $state = failMediaAttachAfterDocumentInsert();
    $file = documentUploadFile('handbook.pdf', 5 * 1024);

    expect(fn () => Livewire::test(CreateDocument::class)
        ->fillForm([
            'name' => 'Staff handbook',
            'file' => $file,
        ])
        ->call('create'))
        ->toThrow(FileIsTooBig::class);

    expect($state->inserted)->toBeTrue()
        ->and(Document::query()->count())->toBe(0)
        ->and(Document::withTrashed()->count())->toBe(0);
});

it('rolls back a course material document when media attach fails after validation', function (): void {
    config(['filament-lms.course_editor.mode' => 'builder']);

    $course = Course::factory()->create();
    $lesson = Lesson::factory()->create(['course_id' => $course->id]);
    $existing = Document::query()->create(['name' => 'Existing handbook']);
    $step = Step::factory()->create([
        'lesson_id' => $lesson->id,
        'material_type' => 'document',
        'material_id' => $existing->getKey(),
    ]);

    $state = failMediaAttachAfterDocumentInsert();
    $file = documentUploadFile('handbook.pdf', 5 * 1024);

    expect(fn () => Livewire::test(CourseCurriculum::class, ['record' => $course])
        ->mountAction('editStep', arguments: [
            'lesson' => $lesson->getKey(),
            'step' => $step->getKey(),
        ])
        ->callAction(TestAction::make('addMaterial')->schemaComponent('material_id'), data: [
            'name' => 'Staff handbook',
            'file' => $file,
        ]))
        ->toThrow(FileIsTooBig::class);

    expect($state->inserted)->toBeTrue()
        ->and(Document::query()->where('name', 'Staff handbook')->exists())->toBeFalse()
        ->and(Document::withTrashed()->count())->toBe(1)
        ->and(Document::query()->whereKey($existing->getKey())->exists())->toBeTrue();
});
