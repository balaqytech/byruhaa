<?php

use App\Filament\Pages\MediaManager;
use App\Modules\Identity\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Slimani\MediaManager\Livewire\MediaBrowser;
use Slimani\MediaManager\Models\File;

test('the upgraded staff media manager renders, uploads and selects a file', function (): void {
    Http::fake(['api.github.com/repos/slimani-dev/filament-media-manager/releases/latest' => Http::response(['tag_name' => 'v0.17.3'])]);
    $this->actingAs(User::factory()->admin()->create(), 'web');

    $this->get(MediaManager::getUrl())->assertSuccessful();

    $disk = filament('media-manager')->getDisk();
    Storage::fake($disk);

    Livewire::test(MediaBrowser::class)
        ->callAction('upload', [
            'files' => [UploadedFile::fake()->image('course-qa.jpg')],
            'caption' => 'Course QA',
            'alt_text' => 'Course QA image',
        ])
        ->assertDispatched('media-uploaded');

    $file = File::query()->where('caption', 'Course QA')->sole();
    expect($file->alt_text)->toBe('Course QA image');
    expect($file->media()->count())->toBe(1);

    Livewire::test(MediaBrowser::class, [
        'isPicker' => true,
        'pickerId' => 'course-qa-picker',
        'statePath' => 'data.featured_image_id',
        'acceptedFileTypes' => ['image/jpeg'],
    ])
        ->call('selectFile', $file->id)
        ->assertSet('selectedItems', ["file-{$file->id}"])
        ->assertDispatched('sync-picker-ids', function ($event, $params) use ($file): bool {
            return $params['statePath'] === 'data.featured_image_id' && $params['ids'] === (string) $file->id;
        });
});
