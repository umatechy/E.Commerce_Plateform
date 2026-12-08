<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Services\ProductDuplicator;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ADR-006 §3.9 (Phase X7, decision D11) — pictures made light for shoppers:
 * stored no larger than 2048 px, as WebP, with smaller copies the storefront
 * offers in srcset; older pictures done by images:optimize.
 */
final class ProductImageSizesTest extends TestCase
{
    use InteractsWithStorefront, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function owner(Store $store): User
    {
        $user = User::factory()->create();
        $store->users()->attach($user, ['role_id' => $this->systemRole($store, 'owner')->id, 'status' => 'active']);

        return $user;
    }

    /** A picture of the given size and format, with a red half so a resize can be checked. */
    private function picture(int $width, int $height, string $format = 'jpg', bool $transparent = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 30, 90, 200, $transparent ? 127 : 0));
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, (int) imagecolorallocate($image, 220, 30, 30));
        ob_start();
        $format === 'png' ? imagepng($image) : imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    private function upload(string $bytes, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $name === 'x.png' ? 'image/png' : 'image/jpeg', null, true);
    }

    public function test_a_large_upload_is_stored_smaller_as_webp_with_copies_for_phones(): void
    {
        $store = $this->openStore();
        $product = $this->product($store, ['slug' => 'rug']);
        $owner = $this->owner($store);

        $this->actingAs($owner)->post("/api/v1/products/{$product->id}/images", ['image' => $this->upload($this->picture(3000, 2000), 'x.jpg')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.width', 2048)->assertJsonPath('data.height', 1365);

        $image = ProductImage::query()->sole();
        $disk = Storage::disk('public');
        $this->assertStringEndsWith('.webp', $image->path);
        $this->assertSame(['320', '640', '1024'], array_map('strval', array_keys($image->sizes)));
        foreach ($image->sizes as $width => $path) {
            [$w, $h, $type] = getimagesizefromstring((string) $disk->get($path));
            $this->assertSame([(int) $width, IMAGETYPE_WEBP], [$w, $type]);
            $this->assertSame((int) round(1365 * $width / 2048), $h);
        }
        $main = (string) $disk->get($image->path);
        $this->assertSame([2048, 1365, IMAGETYPE_WEBP], array_slice(getimagesizefromstring($main), 0, 3));
        $this->assertSame(strlen($main), $image->size_bytes);

        // The storefront offers the copies; a card or cart line takes a small one.
        $srcset = $this->getJson('/api/v1/storefront/products/rug', $this->storefront($store))->assertOk()->json('data.product.images.0.srcset');
        $this->assertMatchesRegularExpression('#-320w\.webp 320w, .*-640w\.webp 640w, .*-1024w\.webp 1024w, .*\.webp 2048w$#', (string) $srcset);
        $this->assertStringEndsWith('-320w.webp', $image->urlFor(200));
        $this->assertStringEndsWith('-1024w.webp', $image->urlFor(700));
        $this->assertSame($image->url(), $image->urlFor(1600));

        // Removing the picture removes every copy.
        $this->actingAs($owner)->deleteJson("/api/v1/products/{$product->id}/images/{$image->public_id}")->assertSuccessful();
        foreach ($image->files() as $path) {
            $this->assertFalse($disk->exists($path), $path);
        }
    }

    public function test_a_duplicated_product_gets_its_own_copies_of_every_size(): void
    {
        $store = $this->openStore();
        $product = $this->product($store);
        $owner = $this->owner($store);
        $this->actingAs($owner)->post("/api/v1/products/{$product->id}/images", ['image' => $this->upload($this->picture(1400, 1400), 'x.jpg')], ['Accept' => 'application/json'])->assertCreated();

        // The service itself: the route's package checks are tested in CollectionsAndMerchandisingTest.
        app(ProductDuplicator::class)->duplicate($product->fresh(), $owner->id);

        [$original, $copy] = ProductImage::query()->orderBy('id')->get()->all();
        $this->assertNotSame($original->product_id, $copy->product_id);
        $this->assertSame(array_keys($original->sizes), array_keys($copy->sizes));
        foreach ($copy->files() as $path) {
            $this->assertTrue(Storage::disk('public')->exists($path), $path);
            $this->assertNotContains($path, $original->files());
        }
    }

    public function test_a_small_picture_is_never_made_larger_and_keeps_its_transparency(): void
    {
        $store = $this->openStore();
        $product = $this->product($store);

        $this->actingAs($this->owner($store))->post("/api/v1/products/{$product->id}/images", ['image' => $this->upload($this->picture(500, 400, 'png', true), 'x.png')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.width', 500);

        $image = ProductImage::query()->sole();
        $this->assertSame(['320'], array_map('strval', array_keys($image->sizes)));
        $webp = imagecreatefromstring((string) Storage::disk('public')->get($image->path));
        $this->assertSame(127, (imagecolorat($webp, 450, 200) >> 24) & 0x7F, 'the transparent half stays transparent');
    }

    public function test_without_webp_the_picture_keeps_its_format(): void
    {
        config(['storefront.images.webp' => false]);
        $store = $this->openStore();
        $product = $this->product($store);

        $this->actingAs($this->owner($store))->post("/api/v1/products/{$product->id}/images", ['image' => $this->upload($this->picture(1500, 1000), 'x.jpg')], ['Accept' => 'application/json'])
            ->assertCreated();
        $image = ProductImage::query()->sole();
        $this->assertStringEndsWith('.jpg', $image->path);
        $this->assertStringEndsWith('-1024w.jpg', $image->sizes['1024']);
    }

    public function test_pictures_from_before_are_made_light_once_and_the_old_file_goes_last(): void
    {
        $store = $this->openStore();
        $product = $this->product($store);
        $disk = Storage::disk('public');
        $old = "stores/{$store->public_id}/products/{$product->public_id}/legacy.jpg";
        $disk->put($old, $this->picture(2600, 1300));
        $legacy = ProductImage::query()->create([
            'store_id' => $store->id, 'product_id' => $product->id, 'disk' => 'public', 'path' => $old,
            'position' => 1, 'width' => 2600, 'height' => 1300, 'size_bytes' => strlen((string) $disk->get($old)),
        ]);
        $missing = ProductImage::query()->create([
            'store_id' => $store->id, 'product_id' => $product->id, 'disk' => 'public', 'path' => "stores/{$store->public_id}/gone.jpg",
            'position' => 2, 'width' => 800, 'height' => 800, 'size_bytes' => 1,
        ]);
        $this->assertNull($legacy->srcset());

        $this->artisan('images:optimize')->expectsOutputToContain('Pictures made light: 1. Skipped (file missing): 1. Failed: 0.')->assertSuccessful();
        $legacy->refresh();
        $this->assertSame([2048, 1024], [$legacy->width, $legacy->height]);
        $this->assertStringEndsWith('legacy.webp', $legacy->path);
        $this->assertCount(3, $legacy->sizes);
        $this->assertFalse($disk->exists($old));
        foreach ($legacy->files() as $path) {
            $this->assertTrue($disk->exists($path), $path);
        }
        $this->assertNull($missing->fresh()->sizes);

        // Again: nothing to do.
        $this->artisan('images:optimize')->expectsOutputToContain('Pictures made light: 0.')->assertSuccessful();
    }
}
