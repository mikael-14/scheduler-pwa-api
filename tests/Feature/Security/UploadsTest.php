<?php

namespace Tests\Feature\Security;

use App\Filament\Pages\Auth\EditProfile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Security review, point 12 (uploads): the profile photo, from the app (POST /api/user/avatar)
 * and from the admin panel (profile, user create / edit). Only JPEG, PNG and WebP, judged by the
 * content and not the name; at most 10 MB; stored re-encoded, under a name of our own. SVG and
 * HTML never pass: served from the panel's own address they would run scripts there.
 */
class UploadsTest extends TestCase
{
    use RefreshDatabase;

    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.cookie)</script></svg>';

    private const HTML = '<!DOCTYPE html><html><body><script>alert(document.cookie)</script></body></html>';

    private const PHP = "<?php system(\$_GET['c']); ?>";

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Filament::setCurrentPanel('admin');
        $this->user = User::factory()->create(['approved_at' => now(), 'status' => true]);
    }

    /**
     * One test each: Livewire's fake upload disk does not take several uploads in one test.
     *
     * @return array<string, array{string, string}> file name, content
     */
    public static function hostileFiles(): array
    {
        return [
            'evil.svg' => ['evil.svg', self::SVG],
            'svg renamed photo.png' => ['photo.png', self::SVG],
            'html renamed page.jpg' => ['page.jpg', self::HTML],
            'selfie.jpg.php' => ['selfie.jpg.php', self::PHP],
            'php renamed selfie.jpg' => ['selfie.jpg', self::PHP],
        ];
    }

    public function test_every_panel_photo_field_takes_only_jpeg_png_and_webp(): void
    {
        // Filament's avatar() calls image(), which allows image/* (SVG too): the field must set
        // its own list after it (App\Filament\Forms\AvatarUpload)
        $field = \App\Filament\Forms\AvatarUpload::make();
        $this->assertSame(['image/jpeg', 'image/png', 'image/webp'], $field->getAcceptedFileTypes());
        $this->assertSame(10240, $field->getMaxSize());

        foreach (['app/Filament/Pages/Auth/EditProfile.php', 'app/Filament/Resources/Users/Pages/CreateUser.php', 'app/Filament/Resources/Users/Pages/EditUser.php'] as $page) {
            $source = file_get_contents(base_path($page));
            $this->assertStringContainsString('AvatarUpload::make()', $source, $page);
            $this->assertStringNotContainsString("FileUpload::make('avatar_url')", $source, $page);
        }
    }

    private function assertNothingStored(): void
    {
        $this->assertNull($this->user->fresh()->avatar_url);
        $this->assertSame([], Storage::disk('public')->allFiles('avatars'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileFiles')]
    public function test_the_panel_profile_refuses_svg_html_and_php(string $name, string $content): void
    {
        $this->actingAs($this->user);

        // Livewire's test uploads take the type from the fake file's name, and a PHP one breaks
        // its fake disk: refused with an error, or not taken at all. Either way nothing is stored.
        // The check by content is in test_the_type_is_judged_by_the_content_not_the_name.
        try {
            Livewire::test(EditProfile::class)
                ->set('data.avatar_url', UploadedFile::fake()->createWithContent($name, $content))
                ->call('save')
                ->assertHasErrors('data.avatar_url');
        } catch (\TypeError) {
        }
        $this->assertNothingStored();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileFiles')]
    public function test_the_type_is_judged_by_the_content_not_the_name(string $name, string $content): void
    {
        // a real file, as the server receives it (not a fake one, whose type comes from its name)
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);
        $file = new UploadedFile($path, $name, null, null, true);
        $rule = 'mimetypes:' . implode(',', \App\Filament\Forms\AvatarUpload::make()->getAcceptedFileTypes());

        $this->assertTrue(validator(['avatar' => $file], ['avatar' => $rule])->fails(), "$name passed as {$file->getMimeType()}");

        // and a real photo passes
        $photo = UploadedFile::fake()->image('photo.jpg', 50, 50);
        $real = new UploadedFile($photo->getRealPath(), 'photo.jpg', null, null, true);
        $this->assertTrue(validator(['avatar' => $real], ['avatar' => $rule])->passes());
        @unlink($path);
    }

    public function test_the_panel_profile_refuses_a_photo_over_10_mb(): void
    {
        $this->actingAs($this->user);

        Livewire::test(EditProfile::class)
            ->set('data.avatar_url', UploadedFile::fake()->image('huge.jpg')->size(11000))
            ->call('save')
            ->assertHasErrors();
        $this->assertNothingStored();
    }

    public function test_the_panel_profile_stores_a_real_photo_re_encoded_under_a_new_name(): void
    {
        $this->actingAs($this->user);

        Livewire::test(EditProfile::class)
            ->set('data.avatar_url', UploadedFile::fake()->image('my selfie.jpg.php.png', 1200, 1200))
            ->call('save')
            ->assertHasNoErrors();

        $path = $this->user->fresh()->avatar_url;
        $this->assertMatchesRegularExpression('#^avatars/[A-Za-z0-9]{40}\.(webp|jpg)$#', $path);
        $size = getimagesizefromstring(Storage::disk('public')->get($path));
        // re-encoded: shrunk to the avatar size (AvatarImage), not the bytes that were sent
        $this->assertLessThanOrEqual(512, max($size[0], $size[1]));
        $this->assertContains($size['mime'], ['image/webp', 'image/jpeg']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileFiles')]
    public function test_the_app_refuses_them_too(string $name, string $content): void
    {
        Sanctum::actingAs($this->user);

        $this->post('/api/user/avatar', ['avatar' => UploadedFile::fake()->createWithContent($name, $content)], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $this->assertNothingStored();
    }
}
