<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tapp\FilamentLms\Models\Document;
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
    $file = UploadedFile::fake()->create('handbook.pdf', 5, 'application/pdf');

    Livewire::test(CreateDocument::class)
        ->fillForm([
            'name' => 'Staff handbook',
            'file' => $file,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $document = Document::query()->where('name', 'Staff handbook')->first();

    expect($document)->not->toBeNull()
        ->and($document?->getFirstMedia())->not->toBeNull();
});

it('honors a raised media library max file size on the document create page', function (): void {
    config(['media-library.max_file_size' => 20 * 1024]);

    $file = UploadedFile::fake()->create('raised-limit-handbook.pdf', 15, 'application/pdf');

    Livewire::test(CreateDocument::class)
        ->fillForm([
            'name' => 'Raised limit handbook',
            'file' => $file,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Document::query()->where('name', 'Raised limit handbook')->exists())->toBeTrue();
});
