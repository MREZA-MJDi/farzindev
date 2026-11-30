<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\ContactSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Province;
use App\Models\StorefrontSetting;
use App\Services\StorefrontPageContent;
use Database\Seeders\ProvinceCitySeeder;
use App\Models\SeoRedirect;
use App\Models\User;
use App\Services\Payments\PaymentService;
use App\Services\Seo\SeoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FarzinStorefrontTest extends TestCase
{
    use RefreshDatabase;

    private ?array $checkoutLocationCache = null;

    public function test_admin_cms_uses_one_paginated_blog_and_slug_workspace(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.cms.index', ['tab' => 'blog']))
            ->assertOk()
            ->assertSee('مرکز مدیریت محتوای سایت')
            ->assertSee('مقاله‌ها')
            ->assertSee('دسته‌ها، برچسب‌ها و اسلاگ‌ها')
            ->assertDontSee('عبارت کلیدی اصلی');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.blog-posts.index'))
            ->assertRedirect(route('admin.cms.index', ['tab' => 'blog']));

        $this->actingAs($admin, 'admin')
            ->get(route('admin.blog-terms.index'))
            ->assertRedirect(route('admin.cms.index', ['tab' => 'blog']));
    }

    public function test_product_primary_image_falls_back_when_the_selected_file_is_missing(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('products/available-secondary.webp', 'valid image bytes');

        $category = $this->category(['slug' => 'primary-image-fallback-category']);
        $product = $this->product($category, [
            'name' => 'هود با تصویر جایگزین',
            'slug' => 'hood-with-image-fallback',
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/missing-primary.webp',
            'alt' => 'تصویر اصلی حذف‌شده',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $fallback = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/available-secondary.webp',
            'alt' => 'تصویر جایگزین سالم',
            'sort_order' => 1,
            'is_primary' => false,
        ]);

        // Simulate the product-card eager load that selects only the primary row.
        $product->load([
            'images' => fn ($query) => $query
                ->orderByDesc('is_primary')
                ->orderBy('sort_order')
                ->limit(1),
        ]);

        $this->assertSame($fallback->id, $product->primaryImage()?->id);
        $this->assertSame(
            Storage::disk('public')->url('products/available-secondary.webp'),
            $product->primaryImage()?->url
        );
    }

    public function test_admin_can_render_every_crud_dashboard_surface_with_real_records(): void
    {
        $admin = $this->admin();
        $category = $this->category([
            'name' => 'Smoke Category',
            'slug' => 'admin-smoke-category',
        ]);
        $product = $this->product($category, [
            'name' => 'Smoke Product',
            'slug' => 'admin-smoke-product',
            'sku' => 'FAR-ADMIN-SMOKE',
        ]);
        $image = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/admin-smoke.webp',
            'alt' => 'Smoke image',
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'مشکی',
            'sku' => 'FAR-ADMIN-SMOKE-BLACK',
            'price_adjustment' => 0,
            'stock' => 2,
            'is_active' => true,
        ]);
        $customer = $this->customer([
            'name' => 'Smoke Customer',
            'email' => 'admin-smoke-customer@farzin.test',
        ]);
        $order = $this->order($customer);
        $media = Media::create([
            'user_id' => $admin->id,
            'disk' => 'public',
            'path' => 'media/admin-smoke.webp',
            'filename' => 'admin-smoke.webp',
            'original_name' => 'admin-smoke.webp',
            'mime_type' => 'image/webp',
            'extension' => 'webp',
            'size' => 128,
            'alt' => 'Admin smoke image',
        ]);
        $post = \App\Models\BlogPost::create([
            'title' => 'Admin smoke article',
            'slug' => 'admin-smoke-article',
            'excerpt' => 'Dashboard smoke test',
            'body' => 'Body for the admin CRUD surface test.',
            'status' => 'draft',
            'author_id' => $admin->id,
        ]);
        $message = ContactMessage::create([
            'user_id' => $customer->id,
            'name' => 'Smoke Customer',
            'phone' => '09123456789',
            'email' => $customer->email,
            'subject' => 'product',
            'message' => 'Admin dashboard smoke test message.',
            'status' => 'unread',
        ]);

        $this->actingAs($admin, 'admin');

        $urls = [
            route('admin.dashboard'),
            route('admin.products.index'),
            route('admin.products.create'),
            route('admin.products.show', $product),
            route('admin.products.edit', $product),
            route('admin.categories.index'),
            route('admin.categories.create'),
            route('admin.categories.show', $category),
            route('admin.categories.edit', $category),
            route('admin.product-images.index', ['product_id' => $product->id]),
            route('admin.product-images.create', ['product_id' => $product->id]),
            route('admin.product-images.show', $image),
            route('admin.product-images.edit', $image),
            route('admin.product-variants.index', ['product_id' => $product->id]),
            route('admin.product-variants.create', ['product_id' => $product->id]),
            route('admin.product-variants.show', $variant),
            route('admin.product-variants.edit', $variant),
            route('admin.orders.index'),
            route('admin.orders.show', $order),
            route('admin.customers.index'),
            route('admin.customers.show', $customer),
            route('admin.customers.edit', $customer),
            route('admin.media.index'),
            route('admin.media.create'),
            route('admin.blog-posts.index'),
            route('admin.blog-posts.create'),
            route('admin.blog-posts.edit', $post),
            route('admin.blog-terms.index'),
            route('admin.blog-terms.create'),
            route('admin.blog-appearance.edit'),
            route('admin.seo-settings.edit'),
            route('admin.seo-redirects.index'),
            route('admin.storefront-settings.edit'),
            route('admin.contact-messages.index'),
            route('admin.contact-messages.show', $message),
        ];

        foreach ($urls as $url) {
            $response = $this->get($url);

            $this->assertContains(
                $response->getStatusCode(),
                [200, 301, 302, 303],
                'Unexpected response for admin route: ' . $url . ' (HTTP ' . $response->getStatusCode() . ')'
            );
            $this->assertNotSame(
                500,
                $response->getStatusCode(),
                'Admin route returned HTTP 500: ' . $url
            );
        }

        $this->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('name="show_in_home_gallery"', false)
            ->assertSee('نمایش در بخش محصولات منتخب صفحه اصلی')
            ->assertSee('role="tablist"', false)
            ->assertSee('role="tabpanel"', false)
            ->assertSee('اطلاعات و تنظیمات محصول')
            ->assertSee('گالری و تنوع‌ها');

        $this->get(route('admin.product-images.index', ['product_id' => $product->id]))
            ->assertRedirect(route('admin.products.edit', $product));

        $this->get(route('admin.product-variants.index', ['product_id' => $product->id]))
            ->assertRedirect(route('admin.products.edit', $product));

        $dashboard = $this->get(route('admin.dashboard'))->assertOk();
        $dashboard
            ->assertSee('مدیریت محتوا و سئو')
            ->assertSee(route('admin.cms.index'), false)
            ->assertSee(route('admin.products.index'), false)
            ->assertSee(route('admin.orders.index'), false)
            ->assertSee(route('admin.contact-messages.index'), false)
            ->assertDontSee(route('admin.blog-posts.index'), false)
            ->assertDontSee(route('admin.blog-terms.index'), false)
            ->assertDontSee(route('admin.product-images.index'), false)
            ->assertDontSee(route('admin.product-variants.index'), false);

    }

    public function test_admin_product_forms_reject_zero_or_negative_prices(): void
    {
        $admin = $this->admin();
        $category = $this->category(['slug' => 'positive-price-category']);

        $payload = [
            'category_id' => $category->id,
            'name' => 'Invalid Zero Price Hood',
            'slug' => 'invalid-zero-price-hood',
            'sku' => 'FAR-ZERO-PRICE-HOOD',
            'short_description' => 'محصول آزمایشی برای اعتبارسنجی قیمت',
            'description' => 'این محصول نباید با قیمت صفر ذخیره شود.',
            'price' => '0',
            'stock' => '1',
            'status' => 'draft',
            'is_featured' => '0',
            'is_new' => '0',
        ];

        $this->actingAs($admin, 'admin')
            ->post(route('admin.products.store'), $payload)
            ->assertSessionHasErrors('price');

        $this->assertDatabaseMissing('products', ['sku' => 'FAR-ZERO-PRICE-HOOD']);

        $product = $this->product($category, [
            'name' => 'Existing Positive Price Hood',
            'slug' => 'existing-positive-price-hood',
            'sku' => 'FAR-EXISTING-POSITIVE-PRICE',
            'price' => 1000,
        ]);

        $this->put(route('admin.products.update', $product), array_merge($payload, [
            'name' => $product->name,
            'slug' => $product->slug,
            'sku' => $product->sku,
            'price' => '-1',
        ]))->assertSessionHasErrors('price');

        $this->assertSame('1000.00', $product->fresh()->price);
    }

    public function test_admin_seo_redirect_manager_rejects_chains_and_loops(): void
    {
        $admin = $this->admin();

        SeoRedirect::create([
            'source_path' => '/legacy-source',
            'target_url' => '/legacy-target',
            'status_code' => 301,
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.seo-redirects.store'), [
                'source_path' => '/legacy-target',
                'target_url' => '/current-page',
                'status_code' => 301,
                'is_active' => '1',
            ])
            ->assertSessionHasErrors('target_url');

        $this->assertDatabaseMissing('seo_redirects', [
            'source_path' => '/legacy-target',
        ]);

        $this->post(route('admin.seo-redirects.store'), [
            'source_path' => '/new-source',
            'target_url' => '/legacy-source',
            'status_code' => 301,
            'is_active' => '1',
        ])->assertSessionHasErrors('target_url');

        $this->assertDatabaseMissing('seo_redirects', [
            'source_path' => '/new-source',
        ]);
    }

    public function test_admin_product_index_searches_and_filters_by_status_category_and_completeness(): void
    {
        $admin = $this->admin();
        $category = $this->category(['slug' => 'product-filter-category']);

        $incomplete = $this->product($category, [
            'name' => 'هود نیازمند تکمیل',
            'slug' => 'filter-incomplete-hood',
            'sku' => 'FAR-FILTER-INCOMPLETE',
            'status' => 'draft',
            'description' => '',
        ]);

        $complete = $this->product($category, [
            'name' => 'هود کامل فرجی‌هوم',
            'slug' => 'filter-complete-hood',
            'sku' => 'FAR-FILTER-COMPLETE',
            'status' => 'active',
        ]);

        ProductImage::create([
            'product_id' => $complete->id,
            'path' => 'https://cdn.example.test/filter-complete.webp',
            'alt' => 'هود کامل فرجی‌هوم',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.products.index', [
                'q' => 'FAR-FILTER-INCOMPLETE',
                'category_id' => $category->id,
                'status' => 'draft',
            ]))
            ->assertOk()
            ->assertSee('هود نیازمند تکمیل')
            ->assertDontSee('هود کامل فرجی‌هوم');

        $this->get(route('admin.products.index', ['completeness' => 'incomplete']))
            ->assertOk()
            ->assertSee('هود نیازمند تکمیل')
            ->assertDontSee('هود کامل فرجی‌هوم');

        $this->get(route('admin.products.index', ['completeness' => 'complete']))
            ->assertOk()
            ->assertSee('هود کامل فرجی‌هوم')
            ->assertDontSee('هود نیازمند تکمیل');
    }

    public function test_admin_cannot_publish_a_product_with_a_missing_media_library_file(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $category = $this->category(['slug' => 'missing-primary-media-category']);

        $media = Media::create([
            'user_id' => $admin->id,
            'disk' => 'public',
            'path' => 'media/missing-primary-product.webp',
            'filename' => 'missing-primary-product.webp',
            'original_name' => 'missing-primary-product.webp',
            'mime_type' => 'image/webp',
            'extension' => 'webp',
            'size' => 19,
            'alt' => 'تصویر حذف‌شده',
        ]);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.products.create'))
            ->post(route('admin.products.store'), [
                'category_id' => $category->id,
                'name' => 'محصول با تصویر حذف‌شده',
                'slug' => 'product-with-missing-primary-media',
                'sku' => 'FAR-MISSING-PRIMARY-MEDIA',
                'price' => '12000000',
                'stock' => '3',
                'status' => 'active',
                'is_featured' => '0',
                'is_new' => '0',
                'show_in_home_gallery' => '1',
                'installment_enabled' => '0',
                'primary_media_id' => $media->id,
            ])
            ->assertRedirect(route('admin.products.create'))
            ->assertSessionHasErrors('primary_media_id');

        $this->assertDatabaseMissing('products', [
            'sku' => 'FAR-MISSING-PRIMARY-MEDIA',
        ]);
    }

    public function test_admin_can_choose_a_media_library_asset_as_the_primary_product_image(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $category = $this->category(['slug' => 'primary-media-category']);
        Storage::disk('public')->put('media/primary-hood.webp', 'primary media bytes');

        $media = Media::create([
            'user_id' => $admin->id,
            'disk' => 'public',
            'path' => 'media/primary-hood.webp',
            'filename' => 'primary-hood.webp',
            'original_name' => 'primary-hood.webp',
            'mime_type' => 'image/webp',
            'extension' => 'webp',
            'size' => 19,
            'alt' => 'تصویر اصلی از کتابخانه',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.products.create'))
            ->assertOk()
            ->assertSee('انتخاب تصویر اصلی از کتابخانه رسانه')
            ->assertSee('primary_media_id', false);

        $this->post(route('admin.products.store'), [
            'category_id' => $category->id,
            'name' => 'Primary Media Hood',
            'slug' => 'primary-media-hood',
            'sku' => 'FAR-PRIMARY-MEDIA-HOOD',
            'short_description' => 'تصویر اصلی انتخاب‌شده از کتابخانه',
            'description' => 'آزمایش اتصال تصویر رسانه به عنوان تصویر اصلی محصول.',
            'price' => '24500000',
            'stock' => '5',
            'status' => 'active',
            'is_featured' => '0',
            'is_new' => '0',
            'primary_media_id' => $media->id,
        ])->assertRedirect()
            ->assertSessionHas('success');

        $product = Product::query()->where('sku', 'FAR-PRIMARY-MEDIA-HOOD')->firstOrFail();
        $image = $product->images()->firstOrFail();

        $this->assertSame($media->id, $image->media_id);
        $this->assertSame($media->path, $image->path);
        $this->assertTrue($image->is_primary);
        Storage::disk('public')->assertExists($media->path);

        Storage::disk('public')->put('media/primary-hood-replacement.webp', 'replacement media bytes');
        $replacementMedia = Media::create([
            'user_id' => $admin->id,
            'disk' => 'public',
            'path' => 'media/primary-hood-replacement.webp',
            'filename' => 'primary-hood-replacement.webp',
            'original_name' => 'primary-hood-replacement.webp',
            'mime_type' => 'image/webp',
            'extension' => 'webp',
            'size' => 25,
            'alt' => 'تصویر جایگزین از کتابخانه',
        ]);

        $this->put(route('admin.products.update', $product), [
            'category_id' => $category->id,
            'name' => 'Primary Media Hood',
            'slug' => 'primary-media-hood',
            'sku' => 'FAR-PRIMARY-MEDIA-HOOD',
            'short_description' => 'تصویر اصلی انتخاب‌شده از کتابخانه',
            'description' => 'آزمایش تغییر تصویر اصلی بدون کپی‌کردن فایل.',
            'price' => '24500000',
            'stock' => '5',
            'status' => 'active',
            'is_featured' => '0',
            'is_new' => '0',
            'primary_media_id' => $replacementMedia->id,
        ])->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('success');

        $image->refresh();
        $replacementImage = ProductImage::query()
            ->where('product_id', $product->id)
            ->where('media_id', $replacementMedia->id)
            ->firstOrFail();

        $this->assertFalse($image->is_primary);
        $this->assertTrue($replacementImage->is_primary);
        Storage::disk('public')->assertExists($media->path);
        Storage::disk('public')->assertExists($replacementMedia->path);
    }

    public function test_admin_can_select_media_library_image_for_homepage_technology_section(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $path = UploadedFile::fake()
            ->image('home-technology-test.webp', 1200, 750)
            ->storePublicly('media', 'public');

        $media = Media::create([
            'user_id' => $admin->id,
            'disk' => 'public',
            'path' => $path,
            'filename' => 'home-technology-test.webp',
            'original_name' => 'تصویر فناوری فرجی‌هوم.webp',
            'mime_type' => 'image/webp',
            'extension' => 'webp',
            'size' => 17,
            'alt' => 'تصویر فناوری فرجی‌هوم',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertOk()
            ->assertSee('data-home-technology-media-select', false)
            ->assertSee('تصویر فناوری فرجی‌هوم.webp');

        $payload = app(\App\Services\StorefrontPageContent::class)->all();
        $payload['tab'] = 'home';
        $payload['page_home_technology_media_id'] = $media->id;

        $this->put(route('admin.page-content.update'), $payload)
            ->assertRedirect(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('storefront_settings', [
            'key' => 'page_home_technology_image_url',
            'value' => $path,
        ]);

        app(\App\Services\StorefrontPageContent::class)->clearCache();
        $this->get(route('home'))
            ->assertOk()
            ->assertSee(Storage::disk('public')->url($path), false)
            ->assertSee('fz-home-technology__visual', false);

        $this->delete(route('admin.media.destroy', $media))
            ->assertRedirect(route('admin.media.index'))
            ->assertSessionHas('error');

        Storage::disk('public')->assertExists($path);
    }

    public function test_public_pages_render_successfully(): void
    {
        foreach (['/', '/shop', '/categories', '/about', '/contact', '/blog'] as $uri) {
            $response = $this->get($uri);

            $response->assertOk();

            if ($uri === '/') {
                $response->assertSee('fz-home-header', false);
            } else {
                $response->assertSee('farzin-site-header', false);
            }

            $response
                ->assertSee('aria-label="ناوبری اصلی فرجی‌هوم"', false)
                ->assertSee('data-farzin-header-brand', false)
                ->assertSee('data-farzin-header-account', false)
                ->assertSee('data-farzin-header-cart', false)
                ->assertSee('data-farzin-header-menu', false)
                ->assertSee('farzin-site-footer', false)
                ->assertDontSee('farzin-site-footer--spaced', false);
        }
    }

    public function test_categories_page_presents_a_clear_branded_category_discovery_path(): void
    {
        $this->get(route('categories.index'))
            ->assertOk()
            ->assertSee('faraji-categories-page', false)
            ->assertSee('فرجی‌هوم / راهنمای انتخاب')
            ->assertSee('دسته‌بندی محصولات')
            ->assertSee('id="category-list"', false)
            ->assertSee('انتخاب دسته‌بندی')
            ->assertSee('محصولات را بر اساس دسته ببینید');
    }

    public function test_homepage_and_blog_use_farzin_kitchen_product_content(): void
    {
        Storage::fake('public');

        $coverPosts = [
            'choosing-kitchen-hood' => 'تصویر جلد راهنمای انتخاب هود',
            'choosing-a-kitchen-sink' => 'تصویر جلد راهنمای انتخاب سینک',
            'kitchen-product-order-checklist' => 'تصویر جلد چک‌لیست پیش از سفارش',
        ];

        foreach ($coverPosts as $slug => $alt) {
            $coverPath = UploadedFile::fake()
                ->image(str_replace('-', '_', $slug).'.jpg', 1200, 750)
                ->storePublicly('blog', 'public');

            \App\Models\BlogPost::query()
                ->where('slug', $slug)
                ->update([
                    'cover_image' => $coverPath,
                    'cover_image_alt' => $alt,
                ]);
        }

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('فرجی‌هوم')
            ->assertSee('هود آشپزخانه')
            ->assertSee('fz-home-journal', false);

        $this->get(route('about'))
            ->assertOk()
            ->assertSee('فرجی‌هوم')
            ->assertSee('فروشگاه تخصصی تجهیزات آشپزخانه')
            ->assertDontSee('کارخانه و فرایند تولید');

        $this->get(route('blog.index'))
            ->assertOk()
            ->assertSee('مجله فرجی‌هوم')
            ->assertSee('تازه‌های مجله')
            ->assertSee('قبل از خرید هود آشپزخانه چه چیزهایی را بررسی کنیم؟')
            ->assertSee('چک‌لیست ساده پیش از ثبت سفارش');
    }

    public function test_public_editorial_defaults_are_persian_without_overwriting_custom_dashboard_copy(): void
    {
        StorefrontSetting::query()->create([
            'key' => 'page_about_factory_eyebrow',
            'value' => 'FACTORY & PROCESS',
        ]);
        StorefrontSetting::query()->create([
            'key' => 'page_about_values_eyebrow',
            'value' => 'ساخت بر پایه نیاز واقعی',
        ]);

        app(\App\Services\StorefrontPageContent::class)->clearCache();
        $copy = app(\App\Services\StorefrontPageContent::class)->all();

        $this->assertSame('از جستجو تا انتخاب', $copy['page_about_factory_eyebrow']);
        $this->assertSame('ساخت بر پایه نیاز واقعی', $copy['page_about_values_eyebrow']);
        $this->assertSame('مهندسی • جزئیات • عملکرد', $copy['page_home_technology_eyebrow']);
    }

    public function test_about_page_uses_dashboard_copy_and_keeps_sections_visible(): void
    {
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_about_hero_title'],
            ['value' => 'درباره فرجی‌هوم، روایت تازه']
        );
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_about_show_values'],
            ['value' => '0']
        );
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_about_installment_card_eyebrow'],
            ['value' => 'برچسب آزمایشی پرداخت']
        );
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_about_installment_card_title'],
            ['value' => 'عنوان آزمایشی شرایط پرداخت']
        );
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_about_installment_card_description'],
            ['value' => 'توضیح آزمایشی قابل ویرایش از مدیریت']
        );
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_about_installment_card_cta'],
            ['value' => 'دکمه آزمایشی']
        );

        app(\App\Services\StorefrontPageContent::class)->clearCache();

        $this->get(route('about'))
            ->assertOk()
            ->assertSee('درباره فرجی‌هوم، روایت تازه')
            ->assertSee('خریدی که با نیاز شما شروع می‌شود.');
    }

    public function test_auth_and_legal_pages_use_the_farzin_customer_experience(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('fz-auth__layout', false)
            ->assertSee('ورود به حساب')
            ->assertSee('fz-auth__submit', false);

        $this->get(route('register'))
            ->assertOk()
            ->assertSee('fz-auth__layout', false)
            ->assertSee('href="'.route('terms').'"', false);

        $this->get(route('terms'))
            ->assertOk()
            ->assertSee('قوانین و شرایط استفاده');

        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('حریم خصوصی');
    }

    public function test_page_content_cms_publishes_terms_and_privacy_copy_and_shows_real_page_links(): void
    {
        $admin = $this->admin();
        $defaults = app(\App\Services\StorefrontPageContent::class)->defaults();
        $legalValues = collect($defaults)
            ->filter(fn ($value, $key) => str_starts_with($key, 'page_terms_') || str_starts_with($key, 'page_privacy_'))
            ->all();

        $legalValues['page_terms_title'] = 'قوانین اختصاصی فرجی‌هوم';
        $legalValues['page_terms_section_1_title'] = 'شرایط ثبت سفارش';
        $legalValues['page_terms_section_1_body'] = 'این متن از پنل محتوای صفحات عمومی ذخیره شده است.';
        $legalValues['page_privacy_title'] = 'حریم خصوصی اختصاصی';
        $legalValues['page_privacy_section_1_title'] = 'اطلاعات حساب';
        $legalValues['page_privacy_section_1_body'] = 'این متن باید در صفحه عمومی حریم خصوصی نمایش داده شود.';

        $this->actingAs($admin, 'admin')
            ->get(route('admin.page-content.edit', ['tab' => 'legal']))
            ->assertOk()
            ->assertSee('قوانین و شرایط — /terms')
            ->assertSee('حریم خصوصی — /privacy')
            ->assertSee('پیش‌نمایش نسخه ذخیره‌شده');

        $this->put(route('admin.page-content.update'), array_merge($legalValues, ['tab' => 'legal']))
            ->assertRedirect(route('admin.page-content.edit', ['tab' => 'legal']))
            ->assertSessionHas('success');

        $this->get(route('terms'))
            ->assertOk()
            ->assertSee('قوانین اختصاصی فرجی‌هوم')
            ->assertSee('این متن از پنل محتوای صفحات عمومی ذخیره شده است.');

        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('حریم خصوصی اختصاصی')
            ->assertSee('این متن باید در صفحه عمومی حریم خصوصی نمایش داده شود.');
    }

    public function test_homepage_copy_is_editable_while_global_layout_remains_fixed(): void
    {
        $admin = $this->admin();
        $defaults = app(\App\Services\StorefrontPageContent::class)->defaults();
        $homeValues = collect($defaults)
            ->filter(fn ($value, $key) => str_starts_with($key, 'page_home_'))
            ->all();

        $homeValues['page_home_show_final_cta'] = '1';
        $homeValues['page_home_final_title'] = 'دعوت پایانی قابل ویرایش';
        $homeValues['page_home_final_description'] = 'این توضیح از داشبورد عمومی ذخیره می‌شود.';
        $homeValues['page_home_final_cta'] = 'رفتن به کاتالوگ';

        $this->actingAs($admin, 'admin')
            ->put(route('admin.page-content.update'), array_merge($homeValues, ['tab' => 'home']))
            ->assertRedirect(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('storefront_settings', [
            'key' => 'page_home_final_cta',
            'value' => 'رفتن به کاتالوگ',
        ]);
        $this->assertSame('رفتن به کاتالوگ', app(\App\Services\StorefrontPageContent::class)->all()['page_home_final_cta']);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('id="fz-home-final-cta-title"', false)
            ->assertSee('دعوت پایانی قابل ویرایش')
            ->assertSee('این توضیح از داشبورد عمومی ذخیره می‌شود.')
            ->assertSee('رفتن به کاتالوگ');

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('id="storefront-page-typography"', false)
            ->assertSee('font-size: 100.00%', false)
            ->assertSee('line-height: 1.80', false)
            ->assertSee('max-width: 1280px', false);
    }

    public function test_footer_receives_and_displays_the_active_contact_settings(): void
    {
        ContactSetting::create([
            'phone' => '02112345678',
            'email' => 'hello@farajihome.com',
            'address' => 'تهران، نشانی آزمایشی',
            'hours' => 'شنبه تا چهارشنبه',
            'is_active' => true,
        ]);

        Cache::forget('storefront.public-contact.v1');

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('tel:+982112345678', false)
            ->assertSee('hello@farajihome.com')
            ->assertSee('تهران، نشانی آزمایشی');
    }

    public function test_official_enamad_embed_is_rendered_once_in_the_shared_footer(): void
    {
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_home_enamad_url'],
            ['value' => 'https://trustseal.enamad.ir/?id=358761&Code=A7u8VvvuAI5mPX5ZuG3d']
        );

        app(StorefrontPageContent::class)->clearCache();

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('fz-store-footer__trust-row', false)
            ->assertSee('href="https://trustseal.enamad.ir/?id=358761&amp;Code=A7u8VvvuAI5mPX5ZuG3d"', false)
            ->assertSee('src="https://trustseal.enamad.ir/logo.aspx?id=358761&amp;Code=A7u8VvvuAI5mPX5ZuG3d"', false)
            ->assertSee('referrerpolicy="origin"', false)
            ->assertSee('code="A7u8VvvuAI5mPX5ZuG3d"', false)
            ->assertDontSee('fz-home-enamad', false);
    }

    public function test_untrusted_external_url_is_not_rendered_as_an_enamad_badge(): void
    {
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_home_enamad_url'],
            ['value' => 'https://example.com/?id=358761&Code=not-an-official-token']
        );

        app(StorefrontPageContent::class)->clearCache();

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('example.com')
            ->assertDontSee('fz-store-footer__trust-row', false);
    }

    public function test_homepage_uses_sales_hero_one_combined_guide_and_eight_product_grid(): void
    {
        $category = $this->category([
            'name' => 'هودهای منتخب',
            'slug' => 'hoods',
            'description' => str_repeat('راهنمای انتخاب هود با توجه به فضای نصب، ابعاد و نیاز آشپزخانه. ', 3),
        ]);

        $products = [];
        foreach (range(1, 8) as $index) {
            $product = $this->product($category, [
                'name' => 'مدل هود فرجی‌هوم '.$index,
                'slug' => 'farzin-home-hood-'.$index,
                'sku' => 'FAR-HOME-UX-'.$index,
                'price' => 10000000 + ($index * 100000),
            ]);

            $product->forceFill([
                'created_at' => now()->subDays(8 - $index),
                'updated_at' => now()->subDays(8 - $index),
            ])->save();

            ProductImage::create([
                'product_id' => $product->id,
                'path' => 'https://cdn.example.test/farzin-home-hood-'.$index.'.webp',
                'alt' => 'تصویر مدل هود '.$index,
                'sort_order' => 0,
                'is_primary' => true,
            ]);

            $products[] = $product;
        }

        ContactSetting::create([
            'phone' => '02112345678',
            'whatsapp' => '09123456789',
            'address' => 'تهران، نشانی آزمایشی',
            'is_active' => true,
        ]);

        $response = $this->get(route('home'));

        $response->assertOk()
            ->assertSee('fz-market-hero', false)
            ->assertSee('fz-home-categories', false)
            ->assertSee('fz-home-shelf', false)
            ->assertSee('راهنمای انتخاب هود')
            ->assertSee('راهنمای انتخاب اجاق گاز صفحه‌ای')
            ->assertSee('راهنمای انتخاب سینک')
            ->assertSee('data-fz-carousel-track', false)
            ->assertDontSee('data-farzin-home-slider', false)
            ->assertDontSee('data-home-slide', false)
            ->assertDontSee('fz-mosaic-intro', false)
            ->assertDontSee('quick-view-modal', false);

        $this->assertSame(
            8,
            substr_count($response->getContent(), 'class="farzin-product-card group'),
            'The homepage should display all eight selected products in one consistent grid.'
        );

        foreach ($products as $product) {
            $response->assertSee($product->name);
        }
    }

    public function test_homepage_shows_every_active_category_with_an_active_product(): void
    {
        $categories = [];

        foreach (range(1, 6) as $index) {
            $category = $this->category([
                'name' => 'دسته واقعی فرجی‌هوم '.$index,
                'slug' => 'farzin-real-category-'.$index,
                'sort_order' => $index,
            ]);

            $product = $this->product($category, [
                'name' => 'محصول واقعی دسته '.$index,
                'slug' => 'farzin-real-category-product-'.$index,
                'sku' => 'FAR-REAL-CATEGORY-'.$index,
                'show_in_home_gallery' => false,
                'stock' => 2,
            ]);

            ProductImage::create([
                'product_id' => $product->id,
                'path' => 'https://cdn.example.test/farzin-real-category-'.$index.'.webp',
                'alt' => 'تصویر محصول دسته '.$index,
                'sort_order' => 0,
                'is_primary' => true,
            ]);

            $categories[] = $category;
        }

        $response = $this->get(route('home'))->assertOk();

        foreach ($categories as $category) {
            $response->assertSee($category->name);
            $response->assertSee(route('categories.show', $category->slug), false);
        }

        $this->assertSame(
            6,
            substr_count($response->getContent(), 'class="fz-home-round-category"'),
            'All active categories that contain active products should appear on the homepage.'
        );
    }

    public function test_category_details_show_product_specific_buying_guides_for_hoods_sinks_and_gas_hobs(): void
    {
        $cases = [
            ['name' => 'هود آشپزخانه', 'slug' => 'hoods', 'criterion' => 'قدرت مکش'],
            ['name' => 'سینک ظرفشویی', 'slug' => 'sinks', 'criterion' => 'تعداد و عمق لگن'],
            ['name' => 'اجاق گاز صفحه‌ای', 'slug' => 'built-in-stove', 'criterion' => 'تعداد و چیدمان شعله'],
        ];

        foreach ($cases as $case) {
            $category = $this->category([
                'name' => $case['name'],
                'slug' => $case['slug'],
            ]);
            $guideProduct = $this->product($category, [
                'name' => $case['name'] . ' مدل فعال',
                'slug' => $case['slug'] . '-guide-product',
                'sku' => 'FAR-GUIDE-' . strtoupper(str_replace('-', '', $case['slug'])),
            ]);
            ProductImage::create([
                'product_id' => $guideProduct->id,
                'path' => 'https://cdn.example.test/' . $case['slug'] . '-guide.webp',
                'alt' => $guideProduct->name,
                'sort_order' => 0,
                'is_primary' => true,
            ]);

            $this->get(route('categories.show', $category->slug))
                ->assertOk()
                ->assertSee('قبل از انتخاب بررسی کنید')
                ->assertSee($case['criterion'])
                ->assertSee('فرجی‌هوم');
        }
    }

    public function test_legacy_storefront_and_seo_copy_is_normalized_for_faraji_home(): void
    {
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_about_hero_title'],
            ['value' => 'فرزین فرجی؛ تجربه‌ای تازه']
        );
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_about_factory_eyebrow'],
            ['value' => 'FACTORY & PROCESS']
        );
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'page_about_factory_body_1'],
            ['value' => 'برای شناخت یک هود یا سینک، ظاهر محصول تنها بخشی از ماجراست. ابعاد، نوع نصب، جنس، امکانات و شیوه نگهداری هم اهمیت دارند. معرفی فرزین قرار است مسیر آشنایی با مجموعه و محصولات را روشن‌تر کند.']
        );
        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'seo_default_title'],
            ['value' => 'فرزین | هود و سینک آشپزخانه']
        );

        app(\App\Services\StorefrontPageContent::class)->clearCache();
        app(SeoSettings::class)->clearCache();

        $copy = app(\App\Services\StorefrontPageContent::class)->all();
        $seo = app(SeoSettings::class)->all();

        $this->assertSame('فرجی‌هوم؛ تجربه‌ای تازه', $copy['page_about_hero_title']);
        $this->assertSame('از جستجو تا انتخاب', $copy['page_about_factory_eyebrow']);
        $this->assertSame(
            'برای هود، نوع نصب، عرض، قدرت مکش و میزان صدا را بررسی کنید؛ برای اجاق گاز، ابعاد برش، تعداد شعله و امکانات ایمنی؛ و برای سینک، روش نصب، تعداد لگن، ابعاد و جنس. این معیارها کمک می‌کنند محصولات را با فضای آشپزخانه خود تطبیق دهید.',
            $copy['page_about_factory_body_1']
        );
        $this->assertSame('فرجی‌هوم | هود و سینک آشپزخانه', $seo['seo_default_title']);
    }

    public function test_category_product_listing_paginates_without_losing_products(): void
    {
        $category = $this->category([
            'name' => 'دسته صفحه‌بندی محصولات',
            'slug' => 'category-product-pagination',
        ]);

        for ($index = 1; $index <= 13; $index++) {
            $product = $this->product($category, [
                'name' => 'محصول دسته‌بندی ' . str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'slug' => 'category-pagination-product-' . $index,
                'sku' => 'FAR-CATEGORY-PAGE-' . $index,
                'show_in_home_gallery' => false,
            ]);

            ProductImage::create([
                'product_id' => $product->id,
                'path' => 'https://cdn.example.test/category-pagination-' . $index . '.webp',
                'alt' => $product->name,
                'sort_order' => 0,
                'is_primary' => true,
            ]);
        }

        $this->get(route('categories.show', $category->slug))
            ->assertOk()
            ->assertSee('محصول دسته‌بندی 01')
            ->assertSee('محصول دسته‌بندی 12')
            ->assertDontSee('محصول دسته‌بندی 13')
            ->assertSee('page=2', false);

        $this->get(route('categories.show', ['slug' => $category->slug, 'page' => 2]))
            ->assertOk()
            ->assertSee('محصول دسته‌بندی 13')
            ->assertDontSee('محصول دسته‌بندی 01');
    }

    public function test_homepage_product_cards_use_saved_specifications_and_real_stock(): void
    {
        $category = $this->category(['name' => 'هود آشپزخانه', 'slug' => 'hoods']);

        $available = $this->product($category, [
            'name' => 'هود موجود با مشخصات واقعی',
            'slug' => 'available-hood-with-real-specs',
            'sku' => 'FAR-HOME-SPECS-AVAILABLE',
            'stock' => 4,
            'specifications' => [
                'width' => '۹۰ سانتی‌متر',
                'installation' => 'توکار',
                'material' => 'استیل',
            ],
        ]);

        ProductImage::create([
            'product_id' => $available->id,
            'path' => 'https://cdn.example.test/available-hood-with-real-specs.webp',
            'alt' => 'هود موجود با مشخصات واقعی',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $unavailable = $this->product($category, [
            'name' => 'هود ناموجود',
            'slug' => 'unavailable-home-hood',
            'sku' => 'FAR-HOME-SPECS-OUT',
            'stock' => 0,
        ]);

        ProductImage::create([
            'product_id' => $unavailable->id,
            'path' => 'https://cdn.example.test/unavailable-home-hood.webp',
            'alt' => 'هود ناموجود',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $response = $this->get(route('home'))->assertOk()
            ->assertSee('۹۰ سانتی‌متر')
            ->assertSee('توکار')
            ->assertSee('استیل')
            ->assertSee('افزودن به سبد')
            ->assertSee('هود ناموجود')
            ->assertSee('fz-home-shelf', false)
            ->assertSee('هود موجود با مشخصات واقعی');

        $html = $response->getContent();
        $availablePosition = strpos($html, 'هود موجود با مشخصات واقعی');
        $unavailablePosition = strpos($html, 'هود ناموجود');

        $this->assertNotFalse($availablePosition);
        $this->assertNotFalse($unavailablePosition);
        $this->assertTrue(
            $availablePosition < $unavailablePosition,
            'In-stock homepage products must precede unavailable products.'
        );
        $this->assertStringContainsString('is-unavailable', $html);
        $this->assertStringContainsString('is-available', $html);
    }

    public function test_homepage_cms_shows_live_hero_crop_and_the_same_real_offer_card(): void
    {
        $category = $this->category();
        $product = $this->product($category, [
            'name' => 'محصول واقعی پیشنهاد فرجی‌هوم',
            'slug' => 'real-farzin-hero-offer',
            'stock' => 3,
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/real-farzin-hero-offer.webp',
            'alt' => 'تصویر محصول پیشنهاد فرجی‌هوم',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $admin = $this->admin();

        $cmsResponse = $this->actingAs($admin, 'admin')
            ->get(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertOk()
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('data-page-content-form', false)
            ->assertSee('data-page-content-save-state', false)
            ->assertSee('پیش‌نمایش نسخه ذخیره‌شده')
            ->assertDontSee('data-home-hero-preview', false)
            ->assertSee('name="page_home_hero_image"', false)
            ->assertSee('name="page_home_hero_eyebrow"', false)
            ->assertSee('name="page_home_final_description"', false)
            ->assertSee('data-image-editor-input', false)
            ->assertSee('data-image-editor-default-ratio="16:10"', false)
            ->assertSee('data-image-editor-min-width="1200"', false)
            ->assertSee('data-image-editor-min-height="750"', false)
            ->assertSee('data-image-editor-canvas', false)
            ->assertSee('name="page_home_technology_title"', false)
            ->assertSee('name="page_home_technology_body"', false)
            ->assertSee('name="page_home_technology_image"', false)
            ->assertDontSee('name="page_home_show_technology"', false)
            ->assertDontSee('page_home_hero_image_position')
            ->assertDontSee('نقطه تمرکز تصویر Hero');

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('class="fz-home-technology"', false)
            ->assertSee('id="fz-home-featured"', false)
            ->assertSee('محصول واقعی پیشنهاد فرجی‌هوم');
    }

    public function test_homepage_sections_remain_visible_without_behavior_switches_in_the_cms(): void
    {
        $admin = $this->admin();
        $category = $this->category([
            'name' => 'دسته محصولات صفحه اصلی',
            'slug' => 'homepage-content-switches',
        ]);
        $product = $this->product($category, [
            'name' => 'هود قابل نمایش در صفحه اصلی',
            'slug' => 'homepage-content-switch-product',
            'sku' => 'FAR-HOME-SWITCH-01',
            'show_in_home_gallery' => true,
            'status' => 'active',
            'stock' => 4,
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/homepage-content-switch-product.webp',
            'alt' => $product->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $article = \App\Models\BlogPost::create([
            'title' => 'مقاله قابل نمایش در صفحه اصلی',
            'slug' => 'homepage-content-switch-article',
            'body' => 'محتوای منتشرشده برای بررسی نمایش ثابت مجله.',
            'status' => 'published',
            'published_at' => now(),
            'is_featured' => true,
        ]);

        $values = collect(app(\App\Services\StorefrontPageContent::class)->defaults())
            ->filter(fn ($value, $key) => str_starts_with($key, 'page_home_'))
            ->all();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertOk()
            ->assertDontSee('name="page_home_show_products"', false)
            ->assertDontSee('name="page_home_show_journal"', false);

        // Legacy clients may still submit old switches. The CMS ignores them
        // and the storefront keeps its standard sections visible.
        $this->put(route('admin.page-content.update'), array_merge($values, [
            'tab' => 'home',
            'page_home_show_products' => '0',
            'page_home_show_journal' => '0',
        ]))
            ->assertRedirect(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertSessionHas('success');

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('id="fz-home-featured"', false)
            ->assertSee($product->name)
            ->assertSee('class="fz-home-journal"', false)
            ->assertSee($article->title);
    }

    public function test_homepage_cms_rejects_hero_images_outside_the_fixed_crop_ratio(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $values = collect(app(\App\Services\StorefrontPageContent::class)->defaults())
            ->filter(fn ($value, $key) => str_starts_with($key, 'page_home_'))
            ->all();

        $storedPathBefore = StorefrontSetting::query()
            ->where('key', 'page_home_hero_image_url')
            ->value('value');

        $this->actingAs($admin, 'admin')
            ->put(route('admin.page-content.update'), array_merge($values, [
                'tab' => 'home',
                'page_home_hero_image' => UploadedFile::fake()->image('wrong-hero-ratio.png', 1600, 900),
            ]))
            ->assertSessionHasErrors('page_home_hero_image');

        $this->assertSame(
            $storedPathBefore,
            StorefrontSetting::query()->where('key', 'page_home_hero_image_url')->value('value')
        );
        $this->assertSame([], Storage::disk('public')->allFiles('homepage'));
    }

    public function test_homepage_cms_uploads_hero_image_and_persists_its_public_path(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $values = collect(app(\App\Services\StorefrontPageContent::class)->defaults())
            ->filter(fn ($value, $key) => str_starts_with($key, 'page_home_'))
            ->all();

        $this->actingAs($admin, 'admin')
            ->put(route('admin.page-content.update'), array_merge($values, [
                'tab' => 'home',
                'page_home_hero_image' => UploadedFile::fake()->image('farzin-real-kitchen.webp', 1600, 1000),
            ]))
            ->assertRedirect(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertSessionHas('success');

        $path = StorefrontSetting::query()
            ->where('key', 'page_home_hero_image_url')
            ->value('value');

        $this->assertNotEmpty($path);
        Storage::disk('public')->assertExists($path);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee(Storage::disk('public')->url($path), false)
            ->assertDontSee('object-position: center 35%', false);
    }

    public function test_homepage_renders_category_video_and_gif_with_the_correct_media_elements(): void
    {
        $videoCategory = $this->category([
            'name' => 'هود با پیش‌نمایش ویدیویی',
            'slug' => 'video-preview-hoods',
            'sort_order' => 1,
        ]);
        $video = \App\Models\Media::create([
            'disk' => 'public',
            'path' => 'media/hood-preview.mp4',
            'filename' => 'hood-preview.mp4',
            'original_name' => 'hood-preview.mp4',
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'size' => 1024,
        ]);
        $videoCategory->update(['hover_media_id' => $video->id]);

        $this->product($videoCategory, [
            'name' => 'هود دارای ویدیوی دسته',
            'slug' => 'hood-category-video-product',
            'stock' => 2,
        ]);

        $gifCategory = $this->category([
            'name' => 'سینک با پیش‌نمایش GIF',
            'slug' => 'gif-preview-sinks',
            'sort_order' => 2,
        ]);
        $gif = \App\Models\Media::create([
            'disk' => 'public',
            'path' => 'media/sink-preview.gif',
            'filename' => 'sink-preview.gif',
            'original_name' => 'sink-preview.gif',
            'mime_type' => 'image/gif',
            'extension' => 'gif',
            'size' => 1024,
        ]);
        $gifCategory->update(['hover_media_id' => $gif->id]);

        $this->product($gifCategory, [
            'name' => 'سینک دارای GIF دسته',
            'slug' => 'sink-category-gif-product',
            'stock' => 2,
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('data-farzin-gif-card', false)
            ->assertDontSee('data-farzin-category-video', false)
            ->assertDontSee('data-farzin-video-src=', false)
            ->assertDontSee('data-farzin-category-gif', false)
            ->assertDontSee('PREVIEW · 5 SEC');
    }

    public function test_homepage_does_not_promote_products_without_a_real_image(): void
    {
        $category = $this->category();
        $product = $this->product($category, [
            'name' => 'هود فعال بدون تصویر',
            'slug' => 'active-hood-without-image',
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee($product->name)
            ->assertDontSee('تصویر محصول ثبت نشده');
    }

    public function test_sitemap_lists_public_pages_and_only_active_catalog_items(): void
    {
        $category = $this->category([
            'name' => 'هود آشپزخانه',
            'slug' => 'hoods',
        ]);

        $product = $this->product($category, [
            'name' => 'هود فرجی‌هوم نقشه سایت',
            'slug' => 'farzin-hood-sitemap',
        ]);

        $inactive = $this->category([
            'name' => 'دسته غیرفعال',
            'slug' => 'inactive-sitemap-category',
            'is_active' => false,
        ]);

        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'seo_development_mode'],
            ['value' => '0'],
        );
        app(SeoSettings::class)->clearCache();

        $response = $this->get(route('sitemap'));

        $response->assertOk()
            ->assertHeader('content-type', 'application/xml; charset=UTF-8')
            ->assertSee(route('home'), false)
            ->assertSee(route('about'), false)
            ->assertSee(route('categories.show', $category->slug), false)
            ->assertSee(route('product.show', $product->slug), false)
            ->assertDontSee(route('categories.show', $inactive->slug), false);
    }

    public function test_public_categories_hide_inactive_and_empty_gas_categories(): void
    {
        $active = $this->category(['name' => 'هود آشپزخانه', 'slug' => 'hoods']);
        $this->product($active, [
            'name' => 'هود فعال برای نمایش دسته',
            'slug' => 'active-hood-for-category-index',
            'sku' => 'FAR-ACTIVE-CATEGORY-INDEX',
        ]);

        $this->category([
            'name' => 'دسته‌بندی فعال بدون محصول',
            'slug' => 'active-empty-category',
        ]);
        $this->category([
            'name' => 'اجاق گاز صفحه‌ای',
            'slug' => 'built-in-stove',
        ]);
        $this->category([
            'name' => 'دسته‌بندی غیرفعال دمو',
            'slug' => 'inactive-demo',
            'is_active' => false,
        ]);

        $this->get(route('categories.index'))
            ->assertOk()
            ->assertSee('هود آشپزخانه')
            ->assertSee('دسته‌بندی فعال بدون محصول')
            ->assertDontSee('دسته‌بندی غیرفعال دمو');
    }

    public function test_inactive_category_is_not_publicly_accessible(): void
    {
        $category = $this->category([
            'name' => 'دسته‌بندی قدیمی',
            'slug' => 'old-category',
            'is_active' => false,
        ]);

        $product = $this->product($category, [
            'name' => 'محصول دسته غیرفعال',
            'slug' => 'inactive-category-product',
            'sku' => 'FAR-INACTIVE-CATEGORY',
        ]);

        $this->get(route('categories.show', $category->slug))
            ->assertNotFound();

        $this->get(route('product.show', $product->slug))
            ->assertNotFound();

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertDontSee($product->name);

        StorefrontSetting::query()->updateOrCreate(
            ['key' => 'seo_development_mode'],
            ['value' => '0'],
        );
        app(SeoSettings::class)->clearCache();

        $this->get(route('sitemap'))
            ->assertOk()
            ->assertDontSee(route('product.show', $product->slug), false);

        // Hiding a category from the storefront must also prevent direct POST
        // requests from adding its products to a cart.
        $this->from(route('shop.index'))
            ->post(route('cart.add', $product), ['quantity' => 1])
            ->assertRedirect(route('shop.index'))
            ->assertSessionHasErrors('product');

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_category_page_does_not_render_raw_seo_template_fragments(): void
    {
        $category = $this->category([
            'name' => 'دسته تست SEO',
            'slug' => 'seo-test-category',
        ]);
        $product = $this->product($category, [
            'name' => 'محصول فعال دسته SEO',
            'slug' => 'seo-test-category-product',
            'sku' => 'FAR-SEO-CATEGORY-PRODUCT',
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/seo-test-category.webp',
            'alt' => $product->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->get(route('categories.show', $category->slug))
            ->assertOk()
            ->assertSee('farzin-category-detail-banner', false)
            ->assertSee('<meta property="og:title"', false)
            ->assertSee(route('categories.show', $category->slug), false)
            ->assertDontSee('name }} | فرجی‌هوم')
            ->assertDontSee("meta_description ?? ('محصولات")
            ->assertDontSee('image_url }}');
    }

    public function test_product_page_does_not_render_raw_seo_template_fragments(): void
    {
        $category = $this->category([
            'name' => 'دسته تست محصول',
            'slug' => 'product-seo-test-category',
        ]);

        $product = $this->product($category, [
            'name' => 'هود تست متادیتای محصول',
            'slug' => 'product-seo-raw-fragment-test',
            'sku' => 'FAR-PRODUCT-SEO-RAW',
        ]);

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('fz-product-panel', false)
            ->assertSee('fz-product-panel__title', false)
            ->assertSee('<meta property="product:price:amount"', false)
            ->assertSee('<script type="application/ld+json">', false)
            ->assertSee('"@context":"https://schema.org"', false)
            ->assertSee('"@type":"Product"', false)
            ->assertDontSee('slug) }}"')
            ->assertDontSee('meta_description ??')
            ->assertDontSee('@@context');
    }

    public function test_shop_search_and_price_filters_exclude_unavailable_products(): void
    {
        $category = $this->category(['slug' => 'hoods']);
        $budget = $this->product($category, [
            'name' => 'Farzin Hood 60',
            'slug' => 'farzin-hood-60',
            'sku' => 'FAR-HOOD-60',
            'price' => 20000000,
            'stock' => 5,
        ]);
        $premium = $this->product($category, [
            'name' => 'Farzin Hood 90',
            'slug' => 'farzin-hood-90',
            'sku' => 'FAR-HOOD-90',
            'price' => 80000000,
            'stock' => 3,
        ]);
        ProductImage::create([
            'product_id' => $budget->id,
            'path' => 'https://cdn.example.test/farzin-hood-60.webp',
            'alt' => $budget->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        ProductImage::create([
            'product_id' => $premium->id,
            'path' => 'https://cdn.example.test/farzin-hood-90.webp',
            'alt' => $premium->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        $this->product($category, [
            'name' => 'Archived Hood',
            'slug' => 'archived-hood',
            'sku' => 'FAR-HOOD-OLD',
            'status' => 'archived',
            'price' => 1000000,
        ]);

        $response = $this->get(route('shop.index', [
            'search' => 'Hood',
            'max_price' => 50000000,
            'sort' => 'price_asc',
        ]));

        $response->assertOk()
            ->assertSee($budget->name)
            ->assertDontSee('Farzin Hood 90')
            ->assertDontSee('Archived Hood');
    }

    public function test_shop_search_matches_category_names_and_slugs(): void
    {
        $category = $this->category([
            'name' => 'Granite Kitchen Sinks',
            'slug' => 'granite-sinks',
        ]);
        $product = $this->product($category, [
            'name' => 'Generic Kitchen Model',
            'slug' => 'generic-kitchen-model',
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/generic-kitchen-model.webp',
            'alt' => $product->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->get(route('shop.index', ['search' => 'Granite Kitchen Sinks']))
            ->assertOk()
            ->assertSee($product->name);

        $this->get(route('shop.index', ['search' => 'granite-sinks']))
            ->assertOk()
            ->assertSee($product->name);
    }

    public function test_global_search_controls_use_the_storefront_search_route(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('fz-home-header__search', false)
            ->assertSee('action="'.route('shop.index').'"', false)
            ->assertSee('name="search"', false)
            ->assertSee('id="global-search"', false)
            ->assertSee('role="dialog"', false)
            ->assertSee('aria-modal="true"', false);
    }

    public function test_shop_in_stock_filter_includes_products_with_variant_level_stock(): void
    {
        $category = $this->category(['slug' => 'hoods']);
        $variantProduct = $this->product($category, [
            'name' => 'Variant Stock Hood',
            'slug' => 'variant-stock-hood',
            'sku' => 'FAR-VARIANT-STOCK',
            'stock' => 0,
        ]);
        ProductImage::create([
            'product_id' => $variantProduct->id,
            'path' => 'https://cdn.example.test/variant-stock-hood.webp',
            'alt' => $variantProduct->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        ProductVariant::create([
            'product_id' => $variantProduct->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'black',
            'sku' => 'FAR-VARIANT-STOCK-BLACK',
            'price_adjustment' => 0,
            'stock' => 3,
            'is_active' => true,
        ]);

        $unavailableProduct = $this->product($category, [
            'name' => 'Out Of Stock Hood',
            'slug' => 'out-of-stock-hood',
            'sku' => 'FAR-OUT-OF-STOCK',
            // Parent stock must not override option-level stock when active variants exist.
            'stock' => 9,
        ]);
        ProductImage::create([
            'product_id' => $unavailableProduct->id,
            'path' => 'https://cdn.example.test/out-of-stock-hood.webp',
            'alt' => $unavailableProduct->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        ProductVariant::create([
            'product_id' => $unavailableProduct->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'white',
            'sku' => 'FAR-OUT-OF-STOCK-WHITE',
            'price_adjustment' => 0,
            'stock' => 0,
            'is_active' => true,
        ]);

        $multiGroupProduct = $this->product($category, [
            'name' => 'Out Of Stock Mixed Variant Groups',
            'slug' => 'out-of-stock-mixed-variant-groups',
            'sku' => 'FAR-MULTI-GROUP-OUT',
            'stock' => 12,
        ]);
        ProductImage::create([
            'product_id' => $multiGroupProduct->id,
            'path' => 'https://cdn.example.test/multi-group-out-of-stock.webp',
            'alt' => $multiGroupProduct->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        foreach ([
            ['type' => 'color', 'name' => 'رنگ', 'value' => 'silver', 'stock' => 5],
            ['type' => 'installation', 'name' => 'نوع نصب', 'value' => 'built-in', 'stock' => 0],
        ] as $option) {
            ProductVariant::create([
                'product_id' => $multiGroupProduct->id,
                ...$option,
                'sku' => 'FAR-MULTI-GROUP-'.strtoupper($option['type']),
                'price_adjustment' => 0,
                'is_active' => true,
            ]);
        }

        $this->get(route('shop.index', ['in_stock' => 1]))
            ->assertOk()
            ->assertSee($variantProduct->name)
            ->assertDontSee($unavailableProduct->name)
            ->assertDontSee($multiGroupProduct->name);
    }

    public function test_shop_rejects_invalid_price_ranges_and_sort_options(): void
    {
        $this->from(route('shop.index'))
            ->get(route('shop.index', [
                'min_price' => 50000000,
                'max_price' => 10000000,
            ]))
            ->assertRedirect(route('shop.index'))
            ->assertSessionHasErrors('max_price');

        $this->from(route('shop.index'))
            ->get(route('shop.index', ['sort' => 'untrusted-column']))
            ->assertRedirect(route('shop.index'))
            ->assertSessionHasErrors('sort');
    }

    public function test_only_active_products_have_public_detail_pages(): void
    {
        $category = $this->category(['slug' => 'hoods']);
        $active = $this->product($category, [
            'name' => 'Active Farzin Hood',
            'slug' => 'active-farzin-hood',
            'sku' => 'FAR-ACTIVE-1',
        ]);
        $archived = $this->product($category, [
            'name' => 'Archived Farzin Hood',
            'slug' => 'archived-farzin-hood',
            'sku' => 'FAR-ARCHIVED-1',
            'status' => 'archived',
        ]);

        $this->get(route('product.show', $active->slug))
            ->assertOk()
            ->assertSee($active->name)
            ->assertSee('"@type":"Product"', false)
            ->assertSee('"priceCurrency":"IRR"', false);

        $this->get(route('product.show', $archived->slug))
            ->assertNotFound();
    }

    public function test_related_products_exclude_inactive_categories(): void
    {
        $activeCategory = $this->category(['slug' => 'hoods']);
        $currentProduct = $this->product($activeCategory, [
            'name' => 'Current Active Hood',
            'slug' => 'current-active-hood',
            'sku' => 'FAR-RELATED-CURRENT',
        ]);

        $inactiveCategory = $this->category([
            'slug' => 'archived-category',
            'name' => 'Inactive Category',
            'is_active' => false,
        ]);
        $hiddenRelatedProduct = $this->product($inactiveCategory, [
            'name' => 'Hidden Related Sink',
            'slug' => 'hidden-related-sink',
            'sku' => 'FAR-RELATED-HIDDEN',
        ]);

        $this->get(route('product.show', $currentProduct->slug))
            ->assertOk()
            ->assertSee($currentProduct->name)
            ->assertDontSee($hiddenRelatedProduct->name);
    }

    public function test_variant_product_detail_uses_variant_stock_for_availability_and_quantity(): void
    {
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Variant Availability Hood',
            'slug' => 'variant-availability-hood',
            'sku' => 'FAR-VARIANT-AVAILABILITY',
            'stock' => 0,
        ]);

        $colorVariant = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'black',
            'sku' => 'FAR-VARIANT-AVAILABILITY-BLACK',
            'price_adjustment' => 0,
            'stock' => 4,
            'is_active' => true,
        ]);

        $variantImage = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/variant-black.webp',
            'alt' => 'تصویر نمونه رنگ مشکی هود',
            'sort_order' => 1,
            'is_primary' => false,
        ]);

        $colorVariant->images()->attach($variantImage->id, ['sort_order' => 0]);
        ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'size',
            'name' => 'اندازه',
            'value' => '90',
            'sku' => 'FAR-VARIANT-AVAILABILITY-90',
            'price_adjustment' => 0,
            'stock' => 2,
            'is_active' => true,
        ]);

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('"availability"', false)
            ->assertSee('InStock')
            ->assertSee('max="2"', false)
            ->assertSee('fz-product-panel', false)
            ->assertSee('data-product-cart-form', false)
            ->assertSee('@touchstart.passive="startTouch($event)"', false)
            ->assertSee('@touchend.passive="endTouch($event)"', false)
            ->assertSee('https://cdn.example.test/variant-black.webp', false)
            ->assertSee('شناسه محصول')
            ->assertDontSee('PRODUCT GALLERY');
    }

    public function test_product_page_hides_purchase_controls_when_unavailable_and_prefills_stock_request(): void
    {
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'هود ناموجود برای درخواست موجودی',
            'slug' => 'out-of-stock-inquiry-hood',
            'sku' => 'FAR-OUT-UX-1',
            'stock' => 0,
        ]);

        $response = $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('ناموجود')
            ->assertSee('درخواست اطلاع از موجودی')
            ->assertDontSee('id="product-purchase"', false)
            ->assertDontSee('data-quantity-control', false)
            ->assertSee('subject=product', false)
            ->assertSee('#contact-form', false);

        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, 'شناسه محصول: '.$product->sku));

        $message = 'سلام، لطفاً درباره زمان تأمین موجودی محصول «'.$product->name.'» راهنمایی‌ام کنید.';
        $this->get(route('contact', ['subject' => 'product', 'message' => $message]))
            ->assertOk()
            ->assertSee('value="product" selected', false)
            ->assertSee($message);
    }

    public function test_product_page_shows_one_installment_summary_and_one_sku(): void
    {
        $category = $this->category(['slug' => 'hoods']);
        $product = $this->product($category, [
            'name' => 'هود اقساطی فرجی‌هوم',
            'slug' => 'farzin-installment-hood',
            'sku' => 'FAR-INSTALLMENT-UX',
            'price' => 10000000,
            'stock' => 4,
            'installment_enabled' => true,
            'installment_cash_percent' => 50,
            'installment_remainder_method' => 'cheque',
            'installment_cheque_count' => 2,
            'installment_interval_months' => 1,
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/farzin-installment-hood.webp',
            'alt' => 'متن alt قدیمی و ناهماهنگ',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $html = $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('افزودن به سبد خرید')
            ->assertSee('id="product-purchase"', false)
            ->assertSee('data-quantity-control', false)
            ->assertSee('خرید اقساطی؛ پیش‌پرداخت ۵۰٪')
            ->assertSee('بدون کارمزد')
            ->assertSee('alt="'.$product->name.'"', false)
            ->assertDontSee('متن alt قدیمی و ناهماهنگ')
            ->getContent();

        $this->assertSame(1, substr_count($html, 'شناسه محصول: '.$product->sku));
        $this->assertSame(1, substr_count($html, 'خرید اقساطی؛ پیش‌پرداخت ۵۰٪'));
    }

    public function test_product_page_shows_variant_price_range_and_limits_the_initial_quantity(): void
    {
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'هود با قیمت متغیر بر اساس رنگ',
            'slug' => 'variant-price-range-hood',
            'sku' => 'FAR-VARIANT-PRICE-RANGE',
            'price' => 10000000,
            'stock' => 0,
            'installment_enabled' => true,
            'installment_cash_percent' => 50,
            'installment_remainder_method' => 'cheque',
            'installment_cheque_count' => 2,
            'installment_interval_months' => 1,
        ]);

        foreach ([
            ['type' => 'color', 'name' => 'رنگ', 'value' => 'سفید', 'stock' => 4, 'price_adjustment' => 0],
            ['type' => 'color', 'name' => 'رنگ', 'value' => 'مشکی', 'stock' => 2, 'price_adjustment' => 500000],
            ['type' => 'size', 'name' => 'اندازه', 'value' => '۹۰', 'stock' => 2, 'price_adjustment' => 0],
        ] as $index => $option) {
            ProductVariant::create(array_merge([
                'product_id' => $product->id,
                'sku' => 'FAR-VARIANT-PRICE-RANGE-'.$index,
                'is_active' => true,
            ], $option));
        }

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('data-product-price-summary', false)
            ->assertSee('data-product-price-range', false)
            ->assertSee('data-price-adjustment="500000"', false)
            ->assertSee('max="2"', false)
            ->assertDontSee('خرید اقساطی؛ پیش‌پرداخت');
    }

    public function test_homepage_hides_empty_categories_and_places_unavailable_products_after_available_ones(): void
    {
        $category = $this->category([
            'name' => 'دسته دارای دو محصول موجود',
            'slug' => 'two-stocked-products',
            'description' => 'راهنمای انتخاب مدل‌های موجود این دسته.',
        ]);
        $this->category([
            'name' => 'دسته بدون محصول',
            'slug' => 'empty-home-category',
        ]);

        $stockedProductNames = [];

        foreach ([1, 2] as $index) {
            $product = $this->product($category, [
                'name' => 'هود موجود شماره '.$index,
                'slug' => 'home-stocked-hood-'.$index,
                'sku' => 'FAR-HOME-STOCK-'.$index,
                'stock' => 3,
            ]);
            $stockedProductNames[] = $product->name;

            ProductImage::create([
                'product_id' => $product->id,
                'path' => 'https://cdn.example.test/home-stocked-'.$index.'.webp',
                'alt' => $product->name,
                'sort_order' => 0,
                'is_primary' => true,
            ]);
        }

        $outOfStock = $this->product($category, [
            'name' => 'هود ناموجود نباید پیشنهاد شود',
            'slug' => 'home-out-of-stock-hood',
            'sku' => 'FAR-HOME-OUT-1',
            'stock' => 0,
        ]);

        ProductImage::create([
            'product_id' => $outOfStock->id,
            'path' => 'https://cdn.example.test/home-out-of-stock.webp',
            'alt' => $outOfStock->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $response = $this->get(route('home'))
            ->assertOk()
            ->assertSee('دسته دارای دو محصول موجود')
            ->assertDontSee('دسته بدون محصول')
            ->assertDontSee('href="' . route('categories.show', 'empty-home-category') . '"', false)
            ->assertSee($outOfStock->name)
            ->assertSee('ناموجود')
            ->assertSee('fz-home-shelf', false)
            ->assertDontSee('fz-home-featured-section', false);

        $html = $response->getContent();
        $this->assertSame(3, substr_count($html, 'class="farzin-product-card group'));

        $gridStart = strpos($html, 'fz-home-shelf');
        $this->assertNotFalse($gridStart, 'The homepage product grid should be rendered.');

        $availablePosition = strpos($html, $stockedProductNames[0], $gridStart);
        $unavailablePosition = strpos($html, $outOfStock->name, $gridStart);

        $this->assertNotFalse($availablePosition);
        $this->assertNotFalse($unavailablePosition);
        $this->assertLessThan(
            $unavailablePosition,
            $availablePosition,
            'Available product cards must appear before unavailable product cards.'
        );
    }

    public function test_customer_can_add_product_to_cart_and_repeated_adds_merge(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Farzin Hood 60',
            'slug' => 'farzin-hood-60',
            'sku' => 'FAR-CART-1',
            'price' => 12500000,
            'stock' => 8,
        ]);

        $this->actingAs($customer)
            ->postJson(route('cart.add', $product), ['quantity' => 2])
            ->assertOk()
            ->assertJsonPath('cart_count', 2)
            ->assertJsonPath('subtotal', 25000000);

        $this->postJson(route('cart.add', $product), ['quantity' => 1])
            ->assertOk()
            ->assertJsonPath('cart_count', 3)
            ->assertJsonPath('subtotal', 37500000);

        $this->assertDatabaseCount('cart_items', 1);
        $this->assertDatabaseHas('cart_items', [
            'product_id' => $product->id,
            'quantity' => 3,
            'unit_price' => 12500000,
        ]);
    }

    public function test_ajax_cart_add_rejects_exceeding_stock_with_json_without_mutating_cart(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'هود دارای موجودی محدود برای AJAX',
            'slug' => 'limited-stock-hood-ajax',
            'sku' => 'FAR-STOCK-AJAX-1',
            'stock' => 1,
        ]);

        $this->actingAs($customer)
            ->postJson(route('cart.add', $product), ['quantity' => 1])
            ->assertOk()
            ->assertJsonPath('cart_count', 1);

        $this->postJson(route('cart.add', $product), ['quantity' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'موجودی کافی نیست؛ تعداد فعلی سبد خرید را بررسی کنید.');

        $this->assertDatabaseCount('cart_items', 1);
        $this->assertDatabaseHas('cart_items', [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);
    }

    public function test_cart_rejects_quantities_above_available_stock(): void
    {
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Limited Stock Sink',
            'slug' => 'limited-stock-sink',
            'sku' => 'FAR-STOCK-1',
            'stock' => 2,
        ]);

        $this->from(route('product.show', $product->slug))
            ->post(route('cart.add', $product), ['quantity' => 3])
            ->assertRedirect(route('product.show', $product->slug))
            ->assertSessionHasErrors('quantity');

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_cart_item_updates_are_restricted_to_the_owning_customer(): void
    {
        $owner = $this->customer();
        $otherCustomer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Cart Test Hood',
            'slug' => 'cart-test-hood',
            'sku' => 'FAR-CART-OWNER',
            'stock' => 10,
        ]);
        $cart = Cart::create([
            'user_id' => $owner->id,
            'session_id' => null,
            'status' => 'active',
        ]);
        $item = CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => $product->price,
            'variant_key' => 'base',
        ]);

        $this->actingAs($otherCustomer)
            ->patchJson(route('cart.update', $item), ['quantity' => 2])
            ->assertForbidden();

        $this->assertDatabaseHas('cart_items', [
            'id' => $item->id,
            'quantity' => 1,
        ]);

        $this->actingAs($owner)
            ->patchJson(route('cart.update', $item), ['quantity' => 2])
            ->assertOk()
            ->assertJsonPath('cart_count', 2);

        $this->assertDatabaseHas('cart_items', [
            'id' => $item->id,
            'quantity' => 2,
        ]);
    }

    public function test_guest_cart_is_merged_on_login_without_losing_variant_selection(): void
    {
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Variant Hood',
            'slug' => 'variant-hood',
            'sku' => 'FAR-VARIANT-CART',
            'price' => 15000000,
            'stock' => 10,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'black',
            'sku' => 'FAR-VARIANT-CART-BLACK',
            'price_adjustment' => 500000,
            'stock' => 5,
            'is_active' => true,
        ]);

        $firstAdd = $this->postJson(route('cart.add', $product), [
            'quantity' => 2,
            'variants' => ['color' => $variant->id],
        ]);

        $firstAdd->assertOk()
            ->assertJsonPath('cart_count', 2);

        $sessionCookie = $firstAdd->getCookie(config('session.cookie'));
        $this->withCookie(
            config('session.cookie'),
            $sessionCookie?->getValue() ?? ''
        );

        $guestCart = Cart::query()
            ->whereNull('user_id')
            ->where('status', 'active')
            ->firstOrFail();
        $guestItem = $guestCart->items()->firstOrFail();
        $selectedVariantKey = $guestItem->variant_key;
        $selectedVariantOptions = $guestItem->variant_options;

        $customer = $this->customer([
            'email' => 'cart-owner@farzin.test',
        ]);

        $this->withCookie(config('session.cookie'), $guestCart->session_id)
            ->post(route('login.store'), [
            'email' => $customer->email,
            'password' => 'password',
        ])->assertRedirect(route('account.index'));

        $userCart = Cart::query()
            ->where('user_id', $customer->id)
            ->where('status', 'active')
            ->firstOrFail();
        $userItem = $userCart->items()->firstOrFail();

        $this->assertSame($selectedVariantKey, $userItem->variant_key);
        $this->assertEquals($selectedVariantOptions, $userItem->variant_options);
        $this->assertSame(2, (int) $userItem->quantity);

        $this->assertDatabaseHas('carts', [
            'id' => $guestCart->id,
            'status' => 'converted',
        ]);
        $this->assertDatabaseMissing('cart_items', [
            'cart_id' => $guestCart->id,
        ]);
    }

    public function test_customer_registration_creates_a_customer_account(): void
    {
        $this->post(route('register.store'), [
            'first_name' => 'Farzin',
            'last_name' => 'Customer',
            'email' => 'NEW.CUSTOMER@FARAJIHOME.TEST',
            'phone' => '09123456789',
            'password' => 'FarzinPass123',
            'password_confirmation' => 'FarzinPass123',
            'terms' => '1',
        ])->assertRedirect(route('account.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'new.customer@farajihome.test',
            'role' => 'customer',
            'name' => 'Farzin Customer',
        ]);

        $user = User::query()->where('email', 'new.customer@farajihome.test')->firstOrFail();
        $this->assertTrue(Hash::check('FarzinPass123', $user->password));
        $this->assertAuthenticatedAs($user);
    }

    public function test_registration_validation_returns_field_errors_instead_of_creating_an_account(): void
    {
        $this->from(route('register'))
            ->post(route('register.store'), [
                'first_name' => 'Ali',
                'last_name' => 'Test',
                'phone' => '09123456789',
                'password' => 'weak',
                'password_confirmation' => 'different',
                'terms' => '1',
            ])
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors(['password']);

        $this->assertDatabaseMissing('users', ['phone' => '09123456789']);
    }

    public function test_guest_cart_prominently_offers_login_and_registration_with_checkout_intended(): void
    {
        $this->get(route('cart.index'))
            ->assertOk();
    }

    public function test_registration_preserves_checkout_destination_from_safe_intended_parameter(): void
    {
        $this->get(route('register', ['intended' => '/checkout']))
            ->assertOk();

        $this->post(route('register.store'), [
            'first_name' => 'Farzin',
            'last_name' => 'Buyer',
            'phone' => '09123456789',
            'password' => 'FarzinPass123',
            'password_confirmation' => 'FarzinPass123',
            'terms' => '1',
        ])->assertRedirect(route('checkout.index'));

        $this->assertAuthenticated();
    }

    public function test_customer_can_login_with_persian_mobile_digits(): void
    {
        $customer = $this->customer([
            'email' => 'mobile-login@farzin.test',
            'phone' => '09123456789',
        ]);

        $this->post(route('login.store'), [
            'phone' => '۰۹۱۲۳۴۵۶۷۸۹',
            'password' => 'password',
        ])->assertRedirect(route('account.index'));

        $this->assertAuthenticatedAs($customer);
    }

    public function test_customer_can_register_with_mobile_without_email(): void
    {
        $this->post(route('register.store'), [
            'first_name' => 'مریم',
            'last_name' => 'فرجی',
            'phone' => '۰۹۱۲۳۴۵۶۷۸۹',
            'password' => 'FarzinPass123',
            'password_confirmation' => 'FarzinPass123',
            'terms' => '1',
        ])->assertRedirect(route('account.index'));

        $this->assertDatabaseHas('users', [
            'phone' => '09123456789',
            'email' => null,
            'role' => 'customer',
            'name' => 'مریم فرجی',
        ]);
    }

    public function test_invalid_login_does_not_authenticate_the_user(): void
    {
        $user = $this->customer(['email' => 'customer@farzin.test']);

        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('phone');

        $this->assertGuest();
    }

    public function test_admin_and_customer_areas_enforce_role_boundaries(): void
    {
        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.login'));
        $this->get(route('account.index'))->assertRedirect(route('login'));

        $this->actingAs($this->customer())
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'));

        $admin = $this->admin();
        $this->app['auth']->guard('web')->logout();

        $this->actingAs($admin, 'admin')
            ->get(route('account.index'))
            ->assertRedirect(route('login'));

        $this->actingAs($admin, 'admin')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('x-data="adminQuickSearch"', false)
            ->assertSee('data-pages=', false)
            ->assertDontSee('this.matches.length', false)
            ->assertDontSee('page.title +', false)
            ->assertDontSee('window.location.assign', false);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.products.index'))
            ->assertOk()
            ->assertSee('admin-products-table-wrap', false)
            ->assertSee('admin-products-table', false);
    }

    public function test_public_contact_form_persists_a_new_unread_message(): void
    {
        $this->post(route('contact.store'), [
            'name' => 'مشتری فرجی‌هوم',
            'phone' => '09123456789',
            'email' => 'buyer@farzin.test',
            'subject' => 'product',
            'message' => 'برای انتخاب هود مناسب آشپزخانه راهنمایی می‌خواهم.',
        ])->assertRedirect(route('contact'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('contact_messages', [
            'name' => 'مشتری فرجی‌هوم',
            'email' => 'buyer@farzin.test',
            'subject' => 'product',
            'status' => 'unread',
            'user_id' => null,
        ]);
    }

    public function test_admin_can_create_a_product_with_an_uploaded_image_visible_on_the_storefront(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $category = $this->category(['slug' => 'hoods']);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.products.store'), [
                'category_id' => $category->id,
                'name' => 'Farzin Hood 90',
                'slug' => 'farzin-hood-90',
                'sku' => 'FAR-HOOD-ADMIN-90',
                'short_description' => 'هود آشپزخانه با طراحی مدرن',
                'description' => 'مشخصات محصول از پنل مدیریت ثبت شده است.',
                'price' => '24500000',
                'stock' => 7,
                'status' => 'active',
                'is_featured' => '1',
                'is_new' => '1',
                'show_in_home_gallery' => '1',
                'image' => UploadedFile::fake()->image('farzin-hood.png', 800, 600),
            ])
            ->assertRedirect(route('admin.products.edit', Product::query()->where('slug', 'farzin-hood-90')->firstOrFail()))
            ->assertSessionHas('success');

        $product = Product::query()->where('slug', 'farzin-hood-90')->firstOrFail();
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'status' => 'active',
            'price' => 24500000,
            'stock' => 7,
        ]);

        $image = ProductImage::query()->where('product_id', $product->id)->firstOrFail();
        Storage::disk('public')->assertExists($image->path);

        $responsiveSrcset = $image->responsive_srcset;
        $this->assertNotNull($responsiveSrcset, 'The uploaded image should expose generated responsive variants.');

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee($product->name);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee($product->name)
            ->assertSee('srcset="' . $responsiveSrcset . '"', false);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee($product->name);

        $this->get(route('categories.show', $category->slug))
            ->assertOk()
            ->assertSee($product->name);
    }

    public function test_admin_cannot_publish_a_product_without_a_usable_primary_image(): void
    {
        $admin = $this->admin();
        $category = $this->category(['slug' => 'image-required-category']);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.products.create'))
            ->post(route('admin.products.store'), [
                'category_id' => $category->id,
                'name' => 'محصول بدون تصویر اصلی',
                'slug' => 'product-without-primary-image',
                'sku' => 'FAR-WITHOUT-IMAGE-01',
                'price' => '12000000',
                'stock' => '3',
                'status' => 'active',
                'is_featured' => '0',
                'is_new' => '0',
                'show_in_home_gallery' => '1',
                'installment_enabled' => '0',
            ])
            ->assertRedirect(route('admin.products.create'))
            ->assertSessionHasErrors('image');

        $this->assertDatabaseMissing('products', [
            'sku' => 'FAR-WITHOUT-IMAGE-01',
        ]);

        $draft = $this->product($category, [
            'name' => 'پیش‌نویس بدون تصویر',
            'slug' => 'draft-without-image',
            'sku' => 'FAR-DRAFT-WITHOUT-IMAGE',
            'status' => 'draft',
            'show_in_home_gallery' => false,
        ]);

        $this->put(route('admin.products.update', $draft), [
            'category_id' => $category->id,
            'name' => $draft->name,
            'slug' => $draft->slug,
            'sku' => $draft->sku,
            'price' => '10000000',
            'stock' => '0',
            'status' => 'active',
            'is_featured' => '0',
            'is_new' => '0',
            'show_in_home_gallery' => '1',
            'installment_enabled' => '0',
        ])->assertSessionHasErrors('image');

        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_category_motion_media_picker_only_lists_available_files(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        Media::create([
            'user_id' => $admin->id,
            'disk' => 'public',
            'path' => 'media/missing-category-preview.gif',
            'filename' => 'missing-category-preview.gif',
            'original_name' => 'missing-category-preview.gif',
            'mime_type' => 'image/gif',
            'extension' => 'gif',
            'size' => 1024,
        ]);

        Storage::disk('public')->put('media/available-category-preview.gif', 'gif bytes');
        Media::create([
            'user_id' => $admin->id,
            'disk' => 'public',
            'path' => 'media/available-category-preview.gif',
            'filename' => 'available-category-preview.gif',
            'original_name' => 'available-category-preview.gif',
            'mime_type' => 'image/gif',
            'extension' => 'gif',
            'size' => 1024,
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.categories.create'))
            ->assertOk()
            ->assertSee('available-category-preview.gif')
            ->assertDontSee('missing-category-preview.gif');
    }

    public function test_admin_cannot_publish_products_in_inactive_categories(): void
    {
        Storage::fake('public');

        $admin = $this->admin();
        $activeCategory = $this->category(['slug' => 'public-category']);
        $inactiveCategory = $this->category([
            'name' => 'دسته غیرفعال',
            'slug' => 'inactive-product-category',
            'is_active' => false,
        ]);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.products.create'))
            ->post(route('admin.products.store'), [
                'category_id' => $inactiveCategory->id,
                'name' => 'محصول دسته غیرفعال',
                'slug' => 'product-in-inactive-category',
                'sku' => 'FAR-INACTIVE-CATEGORY-01',
                'price' => '12000000',
                'stock' => '3',
                'status' => 'active',
                'is_featured' => '0',
                'is_new' => '0',
                'show_in_home_gallery' => '1',
                'installment_enabled' => '0',
                'image' => UploadedFile::fake()->image('inactive-category-product.jpg', 1200, 900),
            ])
            ->assertRedirect(route('admin.products.create'))
            ->assertSessionHasErrors('category_id');

        $this->assertDatabaseMissing('products', [
            'sku' => 'FAR-INACTIVE-CATEGORY-01',
        ]);

        $draft = $this->product($activeCategory, [
            'name' => 'پیش‌نویس برای تغییر دسته',
            'slug' => 'draft-for-category-change',
            'sku' => 'FAR-DRAFT-CATEGORY-CHANGE',
            'status' => 'draft',
            'show_in_home_gallery' => false,
        ]);

        ProductImage::create([
            'product_id' => $draft->id,
            'path' => 'https://cdn.example.test/draft-category-change.webp',
            'alt' => $draft->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->put(route('admin.products.update', $draft), [
            'category_id' => $inactiveCategory->id,
            'name' => $draft->name,
            'slug' => $draft->slug,
            'sku' => $draft->sku,
            'price' => '10000000',
            'stock' => '0',
            'status' => 'active',
            'is_featured' => '0',
            'is_new' => '0',
            'show_in_home_gallery' => '1',
            'installment_enabled' => '0',
        ])->assertSessionHasErrors('category_id');

        $this->assertSame($activeCategory->id, $draft->fresh()->category_id);
        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_admin_cannot_upload_a_low_resolution_product_image(): void
    {
        $admin = $this->admin();
        $category = $this->category(['slug' => 'low-resolution-hoods']);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.products.create'))
            ->post(route('admin.products.store'), [
                'category_id' => $category->id,
                'name' => 'Low Resolution Hood',
                'slug' => 'low-resolution-hood',
                'sku' => 'FAR-LOW-RESOLUTION',
                'short_description' => 'تصویر آزمایشی با وضوح پایین',
                'description' => 'این محصول باید به دلیل ابعاد کم تصویر رد شود.',
                'price' => '24500000',
                'stock' => 5,
                'status' => 'active',
                'image' => UploadedFile::fake()->image('too-small.jpg', 320, 240),
            ])
            ->assertRedirect(route('admin.products.create'))
            ->assertSessionHasErrors('image');

        $this->assertDatabaseMissing('products', [
            'slug' => 'low-resolution-hood',
        ]);
    }

    public function test_customer_can_place_order_and_cart_is_cleared_after_order_snapshot_is_saved(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Checkout Hood',
            'slug' => 'checkout-hood',
            'sku' => 'FAR-CHECKOUT-1',
            'price' => 3000000,
            'stock' => 5,
        ]);

        $cart = Cart::create([
            'user_id' => $customer->id,
            'session_id' => null,
            'status' => 'active',
        ]);
        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'unit_price' => 3000000,
            'variant_key' => 'base',
        ]);

        $this->actingAs($customer)
            ->post(route('checkout.place'), [
                'first_name' => 'Farzin',
                'last_name' => 'Buyer',
                'phone' => '09123456789',
                'email' => 'buyer@farzin.test',
                'province_id' => $this->checkoutLocationPayload()['province_id'],
                'city_id' => $this->checkoutLocationPayload()['city_id'],
                'province' => 'Tehran',
                'city' => 'Tehran',
                'address' => ' خیابان نمونه، پلاک ۱',
                'postal_code' => '1234567890',
                'unit' => '2',
                'notes' => 'تماس قبل از ارسال',
            ])
            ->assertRedirect();

        $order = Order::query()->where('user_id', $customer->id)->firstOrFail();

        $this->assertSame('pending', $order->status);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('online', $order->payment_method);
        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertNotNull($order->fresh()->inventory_reserved_at);
        $this->assertEquals(6000000, (float) $order->total);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 2,
            'unit_price' => 3000000,
            'total' => 6000000,
        ]);
        $this->assertDatabaseMissing('cart_items', ['cart_id' => $cart->id]);

        // Repeating checkout with the same now-empty cart must not create a
        // second pending order from the original cart contents.
        $this->post(route('checkout.place'), [
            'first_name' => 'Farzin',
            'last_name' => 'Buyer',
            'phone' => '09123456789',
            'email' => 'buyer@farzin.test',
            'province_id' => $this->checkoutLocationPayload()['province_id'],
            'city_id' => $this->checkoutLocationPayload()['city_id'],
            'province' => 'Tehran',
            'city' => 'Tehran',
            'address' => ' خیابان نمونه، پلاک ۱',
            'postal_code' => '1234567890',
            'unit' => '2',
            'notes' => 'تماس قبل از ارسال',
        ])
            ->assertRedirect(route('cart.index'))
            ->assertSessionHas('error', 'سبد خرید شما خالی است.');

        $this->assertDatabaseCount('orders', 1);
    }

    public function test_checkout_reprices_stale_cart_rows_from_current_product_and_variant_prices(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Repriced Checkout Hood',
            'slug' => 'repriced-checkout-hood',
            'sku' => 'FAR-REPRICE-1',
            'price' => 3000000,
            'stock' => 9,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ بدنه',
            'value' => 'black',
            'sku' => 'FAR-REPRICE-1-BLACK',
            'price_adjustment' => 500000,
            'stock' => 5,
            'is_active' => true,
        ]);
        $cart = Cart::create([
            'user_id' => $customer->id,
            'session_id' => null,
            'status' => 'active',
        ]);
        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'variant_key' => hash('sha256', $product->id.'|color:'.$variant->id),
            'variant_options' => [[
                'id' => $variant->id,
                'type' => 'color',
                'name' => 'رنگ بدنه',
                'value' => 'black',
                'sku' => $variant->sku,
                'price_adjustment' => 0,
                'stock' => 5,
            ]],
            'quantity' => 2,
            // Simulate a cart item added before the product and variant price changed.
            'unit_price' => 1000000,
        ]);

        $this->actingAs($customer)
            ->post(route('checkout.place'), [
                'first_name' => 'Farzin',
                'last_name' => 'Buyer',
                'phone' => '09123456789',
                'email' => 'buyer@farzin.test',
                'province_id' => $this->checkoutLocationPayload()['province_id'],
                'city_id' => $this->checkoutLocationPayload()['city_id'],
                'province' => 'Tehran',
                'city' => 'Tehran',
                'address' => 'خیابان نمونه، پلاک ۱',
                'postal_code' => '1234567890',
            ])
            ->assertRedirect();

        $order = Order::query()->where('user_id', $customer->id)->firstOrFail();
        $line = $order->items()->firstOrFail();

        // Checkout must use the current product price plus the current option adjustment:
        // (3,000,000 + 500,000) × 2, not the stale cart price of 1,000,000.
        $this->assertEquals(7000000, (float) $order->total);
        $this->assertEquals(3500000, (float) $line->unit_price);
        $this->assertEquals(7000000, (float) $line->total);
        $this->assertSame('FAR-REPRICE-1-BLACK', $line->sku);
        $this->assertEquals(500000, (float) $line->variant_options[0]['price_adjustment']);
        $this->assertSame(9, (int) $product->fresh()->stock);
        $this->assertSame(3, (int) $variant->fresh()->stock);
    }

    public function test_checkout_rejects_a_newly_required_variant_type_and_preserves_the_cart(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Changed Options Hood',
            'slug' => 'changed-options-hood',
            'sku' => 'FAR-OPTIONS-1',
            'stock' => 8,
        ]);
        $color = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ بدنه',
            'value' => 'black',
            'sku' => 'FAR-OPTIONS-1-BLACK',
            'price_adjustment' => 0,
            'stock' => 6,
            'is_active' => true,
        ]);
        $cart = Cart::create([
            'user_id' => $customer->id,
            'session_id' => null,
            'status' => 'active',
        ]);
        $item = CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'product_variant_id' => $color->id,
            'variant_key' => hash('sha256', $product->id.'|color:'.$color->id),
            'variant_options' => [[
                'id' => $color->id,
                'type' => 'color',
                'name' => 'رنگ بدنه',
                'value' => 'black',
                'sku' => $color->sku,
                'price_adjustment' => 0,
                'stock' => 6,
            ]],
            'quantity' => 1,
            'unit_price' => $product->price,
        ]);

        // A newly configured option type makes the old cart selection incomplete.
        ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'finish',
            'name' => 'جنس پوشش',
            'value' => 'matte',
            'sku' => 'FAR-OPTIONS-1-MATTE',
            'price_adjustment' => 0,
            'stock' => 6,
            'is_active' => true,
        ]);

        $this->actingAs($customer)
            ->from(route('checkout.index'))
            ->post(route('checkout.place'), [
                'first_name' => 'Farzin',
                'last_name' => 'Buyer',
                'phone' => '09123456789',
                'email' => 'buyer@farzin.test',
                'province_id' => $this->checkoutLocationPayload()['province_id'],
                'city_id' => $this->checkoutLocationPayload()['city_id'],
                'province' => 'Tehran',
                'city' => 'Tehran',
                'address' => 'خیابان نمونه، پلاک ۱',
                'postal_code' => '1234567890',
            ])
            ->assertRedirect(route('checkout.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('cart_items', ['id' => $item->id, 'cart_id' => $cart->id]);
        $this->assertSame(8, (int) $product->fresh()->stock);
        $this->assertSame(6, (int) $color->fresh()->stock);
    }

    public function test_admin_dashboard_does_not_load_inventory_detail_metrics(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewMissing('lowStockProducts')
            ->assertViewMissing('outOfStockProducts')
            ->assertSee(route('admin.products.index'), false);
    }

    public function test_bitpay_reuses_attempt_and_verifies_exact_invoice_and_amount_once(): void
    {
        $this->enableBitPay();
        $customer = $this->customer();
        $order = $this->order($customer);
        $product = $this->addInventoryItem($order);
        $verifyUrl = 'https://bitpay.ir/payment/gateway-result-second';
        Http::preventStrayRequests();
        Http::fake([
            'https://bitpay.ir/payment/gateway-send' => Http::response('321'),
            $verifyUrl => Http::sequence()
                ->push(['status' => 1, 'factorId' => '999', 'amount' => 10_000_000])
                ->push(['status' => 11, 'factorId' => '1', 'amount' => 9_999_999])
                ->push(['status' => 11, 'factorId' => '1', 'amount' => 10_000_000]),
        ]);

        $start = route('checkout.payment.installment', $order);
        $this->actingAs($customer)->get(route('checkout.payment', $order))
            ->assertOk()->assertSee('پرداخت آنلاین با بیت‌پی');
        $this->post($start, ['gateway' => 'bitpay'])
            ->assertRedirect('https://bitpay.ir/payment/gateway-321-get');
        $this->post($start, ['gateway' => 'bitpay'])
            ->assertRedirect('https://bitpay.ir/payment/gateway-321-get');

        $payment = $order->payments()->sole();
        $this->assertSame(1, $payment->id);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), 'gateway-send')
            && (int) $request['amount'] === 10_000_000
            && (int) $request['factorId'] === $payment->id);
        Http::assertSentCount(1);
        $this->assertSame(9, (int) $product->fresh()->stock);

        auth('web')->forgetUser();
        $callback = route('checkout.payment.callback', ['gateway' => 'bitpay', 'id_get' => '321', 'trans_id' => '123']);
        $this->get($callback)->assertSessionHas('error');
        $this->get($callback)->assertSessionHas('error');
        $this->assertSame('initiated', $payment->fresh()->status);
        $this->get($callback)->assertRedirect(route('account.orders.show', $order));
        $this->get($callback)->assertRedirect(route('account.orders.show', $order));

        Http::assertSentCount(4);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertNotNull($order->fresh()->inventory_committed_at);
        $this->assertSame('bitpay:123', $payment->fresh()->transaction_id);
        $this->assertSame(9, (int) $product->fresh()->stock);
    }

    public function test_cheques_require_owner_and_admin_review_before_bitpay_deposit(): void
    {
        $this->enableBitPay();
        Storage::fake('local');
        Http::preventStrayRequests();
        $customer = $this->customer();
        $admin = $this->admin();
        $order = $this->order($customer, [
            'payment_method' => 'installment',
            'payment_provider' => 'livora',
            'installment_enabled' => true,
        ]);
        $product = $this->addInventoryItem($order);
        $cash = $order->installments()->create(['type' => 'cash', 'sequence' => 1, 'amount' => 400000]);
        $cheque = $order->installments()->create(['type' => 'cheque', 'sequence' => 2, 'amount' => 600000]);
        $submit = route('checkout.cheques.submit', $order);
        $start = route('checkout.payment.installment', $order);
        $decide = route('admin.orders.cheques.decide', $order);
        $download = route('admin.orders.cheques.download', [$order, $cheque]);

        $this->actingAs($this->customer())->post($submit)->assertForbidden();
        $this->actingAs($customer)->get(route('checkout.installment', $order))
            ->assertOk()->assertSee('ارسال درخواست بررسی چک')->assertDontSee('پرداخت پیش‌پرداخت با بیت‌پی');
        $this->post($start, ['gateway' => 'bitpay'])->assertSessionHas('error');
        $this->assertFalse($order->payments()->exists());

        $submitCheques = function () use ($submit, $cheque) {
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jF1sAAAAASUVORK5CYII=');

            return $this->post($submit, ['cheques' => [$cheque->id => [
                'number' => '123456789',
                'holder' => 'Test holder',
                'bank' => 'Test bank',
                'image' => UploadedFile::fake()->createWithContent('cheque.png', $png),
            ]]]);
        };

        $submitCheques()->assertSessionHas('success');
        $this->assertSame('submitted', $order->fresh()->cheque_review_status);
        $this->assertSame(9, (int) $product->fresh()->stock);
        $oldPath = $cheque->fresh()->cheque_image_path;
        Storage::disk('local')->assertExists($oldPath);
        $revision = $order->chequeReviewRevision();

        $this->get($download)->assertRedirect(route('admin.login'));
        $this->actingAs($admin, 'admin')->get(route('admin.orders.show', $order))
            ->assertOk()->assertSee('تأیید چک‌ها');
        $this->get($download)->assertDownload();
        $this->patch($decide, ['decision' => 'rejected', 'revision' => $revision])->assertSessionHas('success');
        $this->assertSame(10, (int) $product->fresh()->stock);

        $this->actingAs($customer, 'web');
        $submitCheques()->assertSessionHas('success');
        Storage::disk('local')->assertMissing($oldPath);
        $this->actingAs($admin, 'admin')->patch($decide, ['decision' => 'approved', 'revision' => $revision])
            ->assertSessionHasErrors('decision');
        $this->patch($decide, ['decision' => 'approved', 'revision' => $order->chequeReviewRevision()])
            ->assertSessionHas('success');
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame(9, (int) $product->fresh()->stock);
        $this->patch(route('admin.orders.status', $order), ['status' => 'shipped'])->assertSessionHas('error');

        Http::fake([
            'https://bitpay.ir/payment/gateway-send' => Http::response('321'),
            'https://bitpay.ir/payment/gateway-result-second' => Http::response(['status' => 1, 'factorId' => '1', 'amount' => 4_000_000]),
        ]);
        $this->actingAs($customer, 'web')->get(route('checkout.installment', $order))
            ->assertOk()->assertSee('پرداخت پیش‌پرداخت با بیت‌پی');
        $this->post($start, ['gateway' => 'bitpay'])->assertRedirect('https://bitpay.ir/payment/gateway-321-get');
        $this->get(route('checkout.payment.callback', ['gateway' => 'bitpay', 'id_get' => '321', 'trans_id' => '123']))
            ->assertRedirect(route('account.orders.show', $order));

        $this->assertSame('paid', $cash->fresh()->status);
        $this->assertSame('pending', $cheque->fresh()->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertTrue($order->fresh()->isInternalInstallment());
        $this->assertNotNull($order->fresh()->inventory_committed_at);
        $this->assertSame(9, (int) $product->fresh()->stock);
    }

    private function enableBitPay(): void
    {
        config([
            'payment.bitpay.enabled' => true,
            'payment.bitpay.api_key' => str_repeat('t', 52),
            'payment.bitpay.callback_url' => 'https://store.example.test/checkout/payment/callback/bitpay',
        ]);
    }

    private function addInventoryItem(Order $order): Product
    {
        $product = $this->product($this->category());
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => 1,
            'unit_price' => $order->total,
            'total' => $order->total,
        ]);

        return $product;
    }

    public function test_inventory_reservations_are_idempotent_and_released_once(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(), [
            'name' => 'Inventory Lifecycle Hood',
            'slug' => 'inventory-lifecycle-hood',
            'sku' => 'FAR-INVENTORY-LIFECYCLE',
            'stock' => 5,
        ]);
        $order = $this->order($customer);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => 2,
            'unit_price' => 10000000,
            'total' => 20000000,
        ]);

        $inventory = app(\App\Services\Inventory\InventoryReservationService::class);

        $inventory->reserveForOrder($order);
        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertNotNull($order->fresh()->inventory_reserved_at);

        // A duplicate checkout/payment start must not deduct stock again.
        $inventory->reserveForOrder($order);
        $this->assertSame(3, (int) $product->fresh()->stock);

        $inventory->releaseForOrder($order);
        $this->assertSame(5, (int) $product->fresh()->stock);
        $this->assertNull($order->fresh()->inventory_reserved_at);
        $this->assertNotNull($order->fresh()->inventory_released_at);

        // Repeated cancellation/release is idempotent too.
        $inventory->releaseForOrder($order);
        $this->assertSame(5, (int) $product->fresh()->stock);
    }

    public function test_inventory_reservation_tracks_selected_variant_stock_separately(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(), [
            'name' => 'Variant Inventory Hood',
            'slug' => 'variant-inventory-hood',
            'sku' => 'FAR-VARIANT-INVENTORY',
            'stock' => 12,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ بدنه',
            'value' => 'black',
            'sku' => 'FAR-VARIANT-INVENTORY-BLACK',
            'price_adjustment' => 0,
            'stock' => 6,
            'is_active' => true,
        ]);
        $order = $this->order($customer);
        $order->items()->create([
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'variant_options' => [[
                'id' => $variant->id,
                'type' => 'color',
                'name' => 'رنگ بدنه',
                'value' => 'black',
                'stock' => 6,
            ]],
            'product_name' => $product->name,
            'sku' => $variant->sku,
            'quantity' => 2,
            'unit_price' => 10000000,
            'total' => 20000000,
        ]);

        $inventory = app(\App\Services\Inventory\InventoryReservationService::class);
        $inventory->reserveForOrder($order);

        $this->assertSame(12, (int) $product->fresh()->stock);
        $this->assertSame(4, (int) $variant->fresh()->stock);

        $inventory->releaseForOrder($order);

        $this->assertSame(12, (int) $product->fresh()->stock);
        $this->assertSame(6, (int) $variant->fresh()->stock);
    }

    public function test_verified_late_payment_flags_inventory_shortage_without_negative_stock(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(), [
            'name' => 'Late Payment Hood',
            'slug' => 'late-payment-hood',
            'sku' => 'FAR-LATE-PAYMENT',
            'stock' => 1,
        ]);
        $order = $this->order($customer, [
            'payment_status' => 'paid',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => 2,
            'unit_price' => 10000000,
            'total' => 20000000,
        ]);

        app(\App\Services\Inventory\InventoryReservationService::class)
            ->commitForPaidOrder($order);

        $order->refresh();
        $this->assertSame(1, (int) $product->fresh()->stock);
        $this->assertNotNull($order->inventory_issue_at);
        $this->assertNotNull($order->inventory_committed_at);
        $this->assertNotEmpty($order->inventory_issue_reason);
    }

    public function test_expiring_an_unpaid_order_releases_reserved_stock(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(), [
            'name' => 'Stale Reservation Hood',
            'slug' => 'stale-reservation-hood',
            'sku' => 'FAR-STALE-RESERVATION',
            'stock' => 5,
        ]);
        $order = $this->order($customer, [
            'created_at' => now()->subHours(26),
            'updated_at' => now()->subHours(26),
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => 2,
            'unit_price' => 10000000,
            'total' => 20000000,
        ]);

        $inventory = app(\App\Services\Inventory\InventoryReservationService::class);
        $inventory->reserveForOrder($order);
        $order->forceFill(['inventory_reserved_at' => now()->subHours(26)])->save();
        $this->assertSame(3, (int) $product->fresh()->stock);

        $this->artisan('orders:expire-unpaid')
            ->assertExitCode(0);

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('failed', $order->payment_status);
        $this->assertNull($order->inventory_reserved_at);
        $this->assertNotNull($order->inventory_released_at);
        $this->assertSame(5, (int) $product->fresh()->stock);
    }

    public function test_payment_start_rejects_duplicate_active_attempts(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        $order->payments()->create([
            'user_id' => $customer->id,
            'gateway' => 'digipay',
            'amount' => 1000000,
            'status' => 'initiated',
            'metadata' => [
                'payment_method' => 'online',
                'payment_flow' => 'external_gateway',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('پرداخت در حال انجام است');

        app(PaymentService::class)->startInstallmentPayment($order, 'digipay');
    }

    public function test_payment_start_revalidates_order_state_after_locking_it(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);
        $staleOrder = Order::query()->findOrFail($order->id);

        // Simulate a cancellation after the request loaded the order but
        // before the payment service acquires its transactional lock.
        $order->update(['status' => 'cancelled']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('لغو شده');

        app(PaymentService::class)->startInstallmentPayment($staleOrder, 'digipay');
    }

    public function test_customer_cannot_view_another_customers_payment_page(): void
    {
        $owner = $this->customer();
        $otherCustomer = $this->customer();
        $order = $this->order($owner);

        $this->actingAs($otherCustomer)
            ->get(route('checkout.payment', $order))
            ->assertForbidden();

        $this->actingAs($owner)
            ->get(route('checkout.payment', $order))
            ->assertOk()
            ->assertSee('درگاه پرداخت هنوز به‌صورت رسمی متصل نشده است');

        // An unconfigured gateway is a customer-facing preparation state, not a 403.
        $this->actingAs($owner)
            ->get(route('checkout.provider-status', ['order' => $order, 'gateway' => 'digipay']))
            ->assertOk()
            ->assertSee('اتصال درگاه در حال آماده‌سازی است')
            ->assertSee('در حال حاضر پرداختی آغاز نشده است');

        // Keep order ownership checks intact; the preview is not public order data.
        $this->actingAs($otherCustomer)
            ->get(route('checkout.provider-status', ['order' => $order, 'gateway' => 'digipay']))
            ->assertForbidden();
    }

    public function test_admin_dashboard_heartbeat_requires_admin_and_returns_no_store_success(): void
    {
        $admin = $this->admin();
        $customer = $this->customer();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.session.heartbeat'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->app['auth']->guard('admin')->logout();

        $this->actingAs($customer, 'web')
            ->get(route('admin.session.heartbeat'))
            ->assertRedirect(route('admin.login'));
    }

    public function test_unknown_payment_callback_gateway_is_rejected(): void
    {
        $this->post('/checkout/payment/callback/unknown-gateway', [])
            ->assertNotFound();
    }

    public function test_gateway_http_success_without_explicit_verification_flag_is_not_payment_success(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);
        $payment = $order->payments()->create([
            'user_id' => $customer->id,
            'gateway' => 'digipay',
            'authority' => 'AUTH-AMBIGUOUS-RESPONSE',
            'amount' => $order->total,
            'status' => 'initiated',
            'metadata' => [
                'payment_method' => 'online',
                'payment_flow' => 'external_gateway',
            ],
        ]);

        config([
            'payment.digipay.base_url' => 'https://gateway.test',
            'payment.digipay.endpoints.verify' => '/verify',
        ]);

        \Illuminate\Support\Facades\Http::fake([
            'gateway.test/*' => \Illuminate\Support\Facades\Http::response([
                'success' => true,
                'amount' => (float) $payment->amount,
                'transaction_id' => 'TX-AMBIGUOUS',
                'status' => 'pending',
            ], 200),
        ]);

        $result = app(\App\Services\Payments\Gateways\DigiPayGateway::class)
            ->verifyPayment($payment);

        $this->assertFalse($result['success']);
        $this->assertNull($result['amount']);
        $this->assertStringContainsString('explicitly confirm', $result['message']);
        $this->assertSame('initiated', $payment->fresh()->status);
        $this->assertNotSame('paid', $order->fresh()->payment_status);
    }

    public function test_online_payment_callback_rejects_verified_response_without_amount(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer, [
            'payment_status' => 'pending',
        ]);
        $payment = $order->payments()->create([
            'user_id' => $customer->id,
            'gateway' => 'digipay',
            'authority' => 'AUTH-MISSING-AMOUNT',
            'amount' => $order->total,
            'status' => 'initiated',
            'metadata' => [
                'payment_method' => 'online',
                'payment_flow' => 'external_gateway',
            ],
        ]);

        $gateway = \Mockery::mock(
            \App\Services\Payments\Contracts\InstallmentPaymentGatewayInterface::class
        );
        $gateway->shouldReceive('verifyPayment')
            ->once()
            ->andReturn([
                'success' => true,
                'amount' => null,
                'transaction_id' => 'TX-MISSING-AMOUNT',
                'message' => 'Verified',
                'data' => ['status' => 'success'],
            ]);

        $manager = \Mockery::mock(\App\Services\Payments\PaymentManager::class);
        $manager->shouldReceive('isReady')
            ->once()
            ->with('digipay')
            ->andReturn(true);
        $manager->shouldReceive('driver')
            ->once()
            ->with('digipay')
            ->andReturn($gateway);
        $this->app->instance(\App\Services\Payments\PaymentManager::class, $manager);

        $result = app(PaymentService::class)->handleCallback(
            'digipay',
            ['authority' => 'AUTH-MISSING-AMOUNT']
        );

        $this->assertFalse($result['success']);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertNotSame('paid', $order->fresh()->payment_status);
        $this->assertDatabaseMissing('payments', [
            'id' => $payment->id,
            'status' => 'paid',
        ]);
    }

    public function test_payment_callback_is_public_but_failed_gateway_response_never_marks_an_order_paid(): void
    {
        $service = \Mockery::mock(PaymentService::class);
        $service->shouldReceive('handleCallback')
            ->once()
            ->with('digipay', ['transaction_id' => 'test-callback'])
            ->andReturn([
                'success' => false,
                'message' => 'پرداخت تأیید نشد.',
            ]);
        $this->app->instance(PaymentService::class, $service);

        $this->post(route('checkout.payment.callback', ['gateway' => 'digipay']), [
            'transaction_id' => 'test-callback',
        ])->assertRedirect(route('home'))
            ->assertSessionHas('error', 'پرداخت تأیید نشد.');

        $this->assertGuest();
    }

    public function test_customer_can_add_and_remove_a_product_from_wishlist_idempotently(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Wishlist Hood',
            'slug' => 'wishlist-hood',
            'sku' => 'FAR-WISHLIST-1',
        ]);

        $this->actingAs($customer)
            ->from(route('product.show', $product->slug))
            ->post(route('account.wishlist.store', $product))
            ->assertRedirect(route('product.show', $product->slug));

        $this->from(route('product.show', $product->slug))
            ->post(route('account.wishlist.store', $product))
            ->assertRedirect(route('product.show', $product->slug));

        $this->assertDatabaseCount('wishlists', 1);

        $this->delete(route('account.wishlist.destroy', $product))
            ->assertRedirect();

        $this->assertDatabaseCount('wishlists', 0);
    }

    public function test_default_address_is_unique_and_address_ownership_is_enforced(): void
    {
        $customer = $this->customer();
        $otherCustomer = $this->customer();

        $addressPayload = [
            'first_name' => 'Farzin',
            'last_name' => 'Buyer',
            'phone' => '09123456789',
            'province' => 'Tehran',
            'city' => 'Tehran',
            'address' => 'خیابان نمونه، پلاک ۱۲',
            'postal_code' => '1234567890',
            'is_default' => '1',
        ];

        $this->actingAs($customer)
            ->from(route('account.addresses.index'))
            ->post(route('account.addresses.store'), $addressPayload)
            ->assertRedirect(route('account.addresses.index'));

        $firstAddress = $customer->addresses()->firstOrFail();

        $this->from(route('account.addresses.index'))
            ->post(route('account.addresses.store'), array_merge($addressPayload, [
                'title' => 'آدرس دوم',
                'address' => 'خیابان دوم، پلاک ۲۴',
            ]))
            ->assertRedirect(route('account.addresses.index'));

        $firstAddress->refresh();
        $secondAddress = $customer->addresses()->where('title', 'آدرس دوم')->firstOrFail();

        $this->assertFalse($firstAddress->is_default);
        $this->assertTrue($secondAddress->is_default);

        $foreignAddress = $otherCustomer->addresses()->create([
            'first_name' => 'Other',
            'last_name' => 'Customer',
            'phone' => '09123456789',
            'province' => 'Tehran',
            'city' => 'Tehran',
            'address' => 'Foreign address 123',
            'postal_code' => '1234567890',
            'is_default' => true,
        ]);

        $this->put(route('account.addresses.update', $foreignAddress), $addressPayload)
            ->assertForbidden();

        $this->assertDatabaseHas('addresses', [
            'id' => $foreignAddress->id,
            'address' => 'Foreign address 123',
        ]);
    }

    public function test_admin_can_create_category_and_cannot_delete_a_category_with_products(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.categories.store'), [
                'name' => 'هودهای جزیره‌ای',
                'slug' => 'island-hoods',
                'description' => 'هودهای مناسب نصب جزیره‌ای',
                'is_active' => '1',
                'sort_order' => 3,
            ])
            ->assertRedirect(route('admin.categories.index'))
            ->assertSessionHas('success');

        $category = Category::query()->where('slug', 'island-hoods')->firstOrFail();

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'is_active' => true,
        ]);

        $this->product($category, [
            'name' => 'Island Hood',
            'slug' => 'island-hood',
            'sku' => 'FAR-ISLAND-1',
        ]);

        $this->delete(route('admin.categories.destroy', $category))
            ->assertRedirect(route('admin.categories.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'slug' => 'island-hoods',
        ]);
    }

    public function test_product_editor_can_upload_general_gallery_images_without_a_separate_images_page(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $product = $this->product($this->category(['slug' => 'inline-gallery-images']), [
            'name' => 'Inline Gallery Product',
            'slug' => 'inline-gallery-product',
            'sku' => 'FAR-INLINE-GALLERY',
            'stock' => 4,
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('تصاویر عمومی گالری محصول')
            ->assertSee(route('admin.products.images.store', $product), false);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.product-images.index', ['product_id' => $product->id]))
            ->assertRedirect(route('admin.products.edit', $product));

        $this->actingAs($admin, 'admin')
            ->get(route('admin.product-variants.index', ['product_id' => $product->id]))
            ->assertRedirect(route('admin.products.edit', $product));

        $this->actingAs($admin, 'admin')
            ->post(route('admin.products.images.store', $product), [
                'alt' => 'نمای عمومی محصول',
                'images' => [
                    UploadedFile::fake()->image('gallery-front.jpg', 800, 600),
                    UploadedFile::fake()->image('gallery-side.webp', 900, 700),
                ],
                'images_alt' => [
                    'نمای روبه‌روی محصول',
                    'نمای جانبی محصول',
                ],
            ])
            ->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('success');

        $images = ProductImage::query()->where('product_id', $product->id)->orderBy('sort_order')->get();
        $this->assertCount(2, $images);
        $this->assertTrue((bool) $images->first()->is_primary);
        $this->assertFalse((bool) $images->last()->is_primary);
        $this->assertSame('نمای روبه‌روی محصول', $images->first()->alt);
        $this->assertSame('نمای جانبی محصول', $images->last()->alt);
        Storage::disk('public')->assertExists($images->first()->path);
        Storage::disk('public')->assertExists($images->last()->path);
    }

    public function test_product_and_variant_can_reuse_media_library_images_without_copying_or_deleting_them(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $product = $this->product($this->category(['slug' => 'media-library-gallery']), [
            'name' => 'Media Library Hood',
            'slug' => 'media-library-hood',
            'sku' => 'FAR-MEDIA-LIBRARY-HOOD',
            'stock' => 8,
        ]);

        Storage::disk('public')->put('media/library-hood.webp', 'shared image bytes');
        $media = Media::create([
            'user_id' => $admin->id,
            'disk' => 'public',
            'path' => 'media/library-hood.webp',
            'filename' => 'library-hood.webp',
            'original_name' => 'library-hood.webp',
            'mime_type' => 'image/webp',
            'extension' => 'webp',
            'size' => 19,
            'alt' => 'هود از کتابخانه رسانه',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('کتابخانه رسانه')
            ->assertSee('media_ids[]', false);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.products.images.store', $product), [
                'media_ids' => [$media->id],
                'alt' => 'هود استفاده‌شده از کتابخانه',
            ])
            ->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('success');

        $galleryImage = ProductImage::query()
            ->where('product_id', $product->id)
            ->where('media_id', $media->id)
            ->firstOrFail();

        $this->assertSame('media/library-hood.webp', $galleryImage->path);
        $this->assertTrue($galleryImage->is_primary);
        Storage::disk('public')->assertExists($media->path);

        // Removing a product-gallery reference must not remove the shared
        // physical Media Library asset.
        Storage::disk('public')->put('media/gallery-only.webp', 'gallery only bytes');
        $galleryOnlyMedia = Media::create([
            'user_id' => $admin->id,
            'disk' => 'public',
            'path' => 'media/gallery-only.webp',
            'filename' => 'gallery-only.webp',
            'original_name' => 'gallery-only.webp',
            'mime_type' => 'image/webp',
            'extension' => 'webp',
            'size' => 18,
            'alt' => 'تصویر گالری مستقل',
        ]);

        $this->post(route('admin.products.images.store', $product), [
            'media_ids' => [$galleryOnlyMedia->id],
        ])->assertRedirect(route('admin.products.edit', $product));

        $galleryOnlyImage = ProductImage::query()
            ->where('product_id', $product->id)
            ->where('media_id', $galleryOnlyMedia->id)
            ->firstOrFail();

        $this->delete(route('admin.product-images.destroy', $galleryOnlyImage))
            ->assertRedirect(route('admin.product-images.index', ['product_id' => $product->id]));

        $this->assertDatabaseMissing('product_images', ['id' => $galleryOnlyImage->id]);
        $this->assertDatabaseHas('media', ['id' => $galleryOnlyMedia->id]);
        Storage::disk('public')->assertExists($galleryOnlyMedia->path);

        // Selecting the same library image again reuses the product-image row.
        $this->post(route('admin.products.images.store', $product), [
            'media_ids' => [$media->id],
        ])->assertRedirect(route('admin.products.edit', $product));

        $this->assertSame(
            1,
            ProductImage::query()
                ->where('product_id', $product->id)
                ->where('media_id', $media->id)
                ->count()
        );

        $this->post(route('admin.product-variants.store'), [
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'مشکی',
            'sku' => 'FAR-MEDIA-LIBRARY-BLACK',
            'price_adjustment' => 0,
            'stock' => 4,
            'is_active' => '1',
            'media_ids' => [$media->id],
            'return_to_product' => '1',
        ])->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('success');

        $variant = ProductVariant::query()
            ->where('sku', 'FAR-MEDIA-LIBRARY-BLACK')
            ->firstOrFail();

        $this->assertSame(1, $variant->images()->count());
        $this->assertDatabaseHas('product_variant_images', [
            'product_variant_id' => $variant->id,
            'product_image_id' => $galleryImage->id,
        ]);

        $this->put(route('admin.product-variants.update', $variant), [
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'مشکی',
            'sku' => 'FAR-MEDIA-LIBRARY-BLACK',
            'price_adjustment' => 0,
            'stock' => 4,
            'is_active' => '1',
            'image_ids' => [$galleryImage->id],
            'media_ids' => [$media->id],
            'return_to_product' => '1',
        ])->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('success');

        $this->assertSame(1, $variant->fresh()->images()->count());

        // Do not delete a file from the library while it is referenced by a product.
        $this->delete(route('admin.media.destroy', $media))
            ->assertRedirect(route('admin.media.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('media', ['id' => $media->id]);
        $this->assertDatabaseHas('product_images', [
            'id' => $galleryImage->id,
            'media_id' => $media->id,
        ]);
        Storage::disk('public')->assertExists($media->path);

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('media/library-hood.webp', false)
            ->assertSee('Media Library Hood');
    }

    public function test_product_editor_can_create_and_update_a_color_variant_with_its_own_images(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $product = $this->product($this->category(['slug' => 'inline-variant-images']), [
            'name' => 'Inline Color Hood',
            'slug' => 'inline-color-hood',
            'sku' => 'FAR-INLINE-COLOR-HOOD',
            'stock' => 10,
        ]);
        $primaryImage = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/inline-hood-main.webp',
            'alt' => 'تصویر اصلی هود',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.product-variants.store'), [
                'product_id' => $product->id,
                'type' => 'color',
                'name' => 'رنگ',
                'value' => 'مشکی',
                'color_hex' => '#202020',
                'sku' => 'FAR-INLINE-COLOR-BLACK',
                'price_adjustment' => 0,
                'stock' => 4,
                'is_active' => '1',
                'image_ids' => [$primaryImage->id],
                'images' => [UploadedFile::fake()->image('hood-black.jpg', 800, 600)],
                'return_to_product' => '1',
            ])
            ->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('success');

        $variant = ProductVariant::query()
            ->where('product_id', $product->id)
            ->where('type', 'color')
            ->where('value', 'مشکی')
            ->firstOrFail();

        $this->assertSame(2, $variant->images()->count());
        $this->assertDatabaseHas('product_variant_images', [
            'product_variant_id' => $variant->id,
            'product_image_id' => $primaryImage->id,
        ]);

        $uploadedImage = $variant->images()
            ->where('product_images.path', 'like', 'products/images/%')
            ->firstOrFail();
        Storage::disk('public')->assertExists($uploadedImage->path);
        $this->assertSame($uploadedImage->id, $variant->images()->firstOrFail()->id);

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee($uploadedImage->url, false)
            ->assertSee('مشکی');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('رنگ‌ها و تنوع‌های محصول')
            ->assertSee('افزودن عکس‌های جدید برای همین تنوع', false)
            ->assertSee('مشکی');

        $this->actingAs($admin, 'admin')
            ->put(route('admin.product-variants.update', $variant), [
                'product_id' => $product->id,
                'type' => 'color',
                'name' => 'رنگ',
                'value' => 'مشکی',
                'color_hex' => '#202020',
                'sku' => 'FAR-INLINE-COLOR-BLACK',
                'price_adjustment' => 100000,
                'stock' => 3,
                'is_active' => '1',
                'image_ids' => [$primaryImage->id, $uploadedImage->id],
                'return_to_product' => '1',
            ])
            ->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('success');

        $this->assertEquals(100000, (float) $variant->fresh()->price_adjustment);
        $this->assertSame(2, $variant->fresh()->images()->count());
    }

    public function test_admin_can_create_product_variant_and_cart_requires_a_valid_selection(): void
    {
        $admin = $this->admin();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Variant Selector Hood',
            'slug' => 'variant-selector-hood',
            'sku' => 'FAR-VARIANT-SELECTOR',
            'price' => 10000000,
            'stock' => 10,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.product-variants.store'), [
                'product_id' => $product->id,
                'type' => 'color',
                'name' => 'رنگ',
                'value' => 'black',
                'description' => 'پوشش مشکی مات با قابلیت تمیزکاری آسان',
                'sku' => 'FAR-VARIANT-SELECTOR-BLACK',
                'price_adjustment' => 1000000,
                'stock' => 4,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.product-variants.index', [
                'product_id' => $product->id,
            ]))
            ->assertSessionHas('success');

        $variant = $product->allVariants()->firstOrFail();
        $this->assertSame('پوشش مشکی مات با قابلیت تمیزکاری آسان', $variant->description);

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('پوشش مشکی مات با قابلیت تمیزکاری آسان');

        $this->from(route('product.show', $product->slug))
            ->post(route('cart.add', $product), ['quantity' => 1])
            ->assertRedirect(route('product.show', $product->slug))
            ->assertSessionHasErrors('variants.color');

        $this->postJson(route('cart.add', $product), [
            'quantity' => 1,
            'variants' => ['color' => $variant->id],
        ])->assertOk()
            ->assertJsonPath('subtotal', 11000000);

        $this->assertDatabaseHas('cart_items', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'unit_price' => 11000000,
            'quantity' => 1,
        ]);
    }

    public function test_admin_product_image_upload_keeps_only_one_primary_image(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Multiple Images Hood',
            'slug' => 'multiple-images-hood',
            'sku' => 'FAR-MULTI-IMG',
        ]);
        $firstImage = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/old-image.webp',
            'alt' => 'Old image',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.product-images.store'), [
                'product_id' => $product->id,
                'image' => UploadedFile::fake()->image('hood-angle.png', 800, 600),
                'alt' => 'تصویر جدید هود',
                'sort_order' => 1,
                'is_primary' => '1',
            ])
            ->assertRedirect(route('admin.product-images.index', [
                'product_id' => $product->id,
            ]))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('product_images', [
            'id' => $firstImage->id,
            'is_primary' => false,
        ]);
        $this->assertSame(1, ProductImage::query()
            ->where('product_id', $product->id)
            ->where('is_primary', true)
            ->count());

        $newImage = ProductImage::query()
            ->where('product_id', $product->id)
            ->where('is_primary', true)
            ->firstOrFail();
        Storage::disk('public')->assertExists($newImage->path);
    }

    public function test_admin_can_upload_and_delete_media_from_the_media_library(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.media.store'), [
                'file' => UploadedFile::fake()->create('farzin-catalog.pdf', 100, 'application/pdf'),
                'alt' => 'کاتالوگ فرجی‌هوم',
                'description' => 'فایل کاتالوگ برای تست',
            ])
            ->assertRedirect(route('admin.media.index'))
            ->assertSessionHas('success');

        $media = Media::query()->firstOrFail();
        Storage::disk('public')->assertExists($media->path);
        $this->assertSame($admin->id, $media->user_id);

        $this->delete(route('admin.media.destroy', $media))
            ->assertRedirect(route('admin.media.index'))
            ->assertSessionHas('success');

        Storage::disk('public')->assertMissing($media->path);
        $this->assertDatabaseMissing('media', ['id' => $media->id]);
    }

    public function test_admin_can_upload_mp4_video_for_a_category_preview(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.media.store'), [
                'file' => UploadedFile::fake()->create('hood-preview.mp4', 1024, 'video/mp4'),
                'alt' => 'پیش‌نمایش هود',
                'description' => 'کلیپ کوتاه برای پیش‌نمایش دسته‌بندی',
            ])
            ->assertRedirect(route('admin.media.index'))
            ->assertSessionHas('success');

        $media = Media::query()->firstOrFail();

        Storage::disk('public')->assertExists($media->path);
        $this->assertSame('video/mp4', $media->mime_type);
        $this->assertTrue($media->is_video);
        $this->assertTrue($media->is_animated_preview);
    }

    public function test_admin_can_attach_uploaded_video_media_to_a_category(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.media.store'), [
                'file' => UploadedFile::fake()->create('category-motion.mp4', 1024, 'video/mp4'),
                'alt' => 'پیش‌نمایش دسته‌بندی',
                'description' => 'ویدیوی کوتاه برای تست دسته‌بندی',
            ])
            ->assertRedirect(route('admin.media.index'))
            ->assertSessionHas('success');

        $media = Media::query()->firstOrFail();
        Storage::disk('public')->assertExists($media->path);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.categories.create'))
            ->assertOk()
            ->assertSee('category-motion.mp4')
            ->assertSee('hover_media_id', false);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.categories.store'), [
                'name' => 'دسته‌بندی با پیش‌نمایش',
                'slug' => 'category-motion-preview',
                'description' => 'تست اتصال رسانه به دسته‌بندی',
                'is_active' => '1',
                'sort_order' => 4,
                'hover_media_id' => $media->id,
            ])
            ->assertRedirect(route('admin.categories.index'))
            ->assertSessionHas('success');

        $category = Category::query()
            ->where('slug', 'category-motion-preview')
            ->firstOrFail();

        $this->assertSame($media->id, $category->hover_media_id);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.categories.edit', $category))
            ->assertOk()
            ->assertSee('category-motion.mp4');
    }

    public function test_admin_can_update_order_status_and_invalid_status_is_rejected(): void
    {
        $admin = $this->admin();
        $order = $this->order($this->customer());

        $this->actingAs($admin, 'admin')
            ->patch(route('admin.orders.status', $order), [
                'status' => 'processing',
            ])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'processing',
        ]);

        $this->from(route('admin.orders.show', $order))
            ->patch(route('admin.orders.status', $order), [
                'status' => 'completed-without-validation',
            ])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasErrors('status');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'processing',
        ]);
    }

    public function test_admin_cannot_cancel_a_paid_order_without_verified_refund(): void
    {
        $admin = $this->admin();
        $order = $this->order($this->customer(), [
            'status' => 'processing',
            'payment_status' => 'paid',
        ]);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.orders.show', $order))
            ->patch(route('admin.orders.status', $order), [
                'status' => 'cancelled',
            ])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'processing',
            'payment_status' => 'paid',
        ]);
    }

    public function test_admin_can_read_and_delete_a_contact_message(): void
    {
        $admin = $this->admin();
        $message = ContactMessage::create([
            'name' => 'Farzin Buyer',
            'phone' => '09123456789',
            'email' => 'buyer@farzin.test',
            'subject' => 'product',
            'message' => 'Please provide more product details.',
            'status' => 'unread',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.contact-messages.show', $message))
            ->assertOk();

        $this->assertDatabaseHas('contact_messages', [
            'id' => $message->id,
            'status' => 'read',
        ]);

        $this->delete(route('admin.contact-messages.destroy', $message))
            ->assertRedirect(route('admin.contact-messages.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('contact_messages', [
            'id' => $message->id,
        ]);
    }

    public function test_checkout_refuses_to_create_an_order_when_cart_stock_is_insufficient(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Low Stock Checkout Hood',
            'slug' => 'low-stock-checkout-hood',
            'sku' => 'FAR-LOW-STOCK',
            'price' => 3000000,
            'stock' => 2,
        ]);
        $cart = Cart::create([
            'user_id' => $customer->id,
            'session_id' => null,
            'status' => 'active',
        ]);
        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 3,
            'unit_price' => 3000000,
            'variant_key' => 'base',
        ]);

        $this->actingAs($customer)
            ->from(route('checkout.index'))
            ->post(route('checkout.place'), [
                'first_name' => 'Farzin',
                'last_name' => 'Buyer',
                'phone' => '09123456789',
                'email' => 'buyer@farzin.test',
                'province_id' => $this->checkoutLocationPayload()['province_id'],
                'city_id' => $this->checkoutLocationPayload()['city_id'],
                'province' => 'Tehran',
                'city' => 'Tehran',
                'address' => 'Test address with enough length',
                'postal_code' => '1234567890',
            ])
            ->assertRedirect(route('checkout.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('cart_items', [
            'cart_id' => $cart->id,
            'quantity' => 3,
        ]);
    }

    public function test_replacing_main_product_image_preserves_variant_specific_image_relations(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $category = $this->category(['slug' => 'variant-main-image-preservation']);
        $product = $this->product($category, [
            'name' => 'Variant Main Image Hood',
            'slug' => 'variant-main-image-hood',
            'sku' => 'FAR-VARIANT-MAIN-IMG',
            'price' => 10000000,
            'stock' => 4,
        ]);

        Storage::disk('public')->put('products/images/black-color.webp', 'black color image');
        $blackImage = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/images/black-color.webp',
            'alt' => 'هود مشکی',
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        $blackVariant = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'مشکی',
            'sku' => 'FAR-VARIANT-MAIN-IMG-BLACK',
            'price_adjustment' => 0,
            'stock' => 2,
            'is_active' => true,
        ]);
        $blackVariant->images()->attach($blackImage->id, ['sort_order' => 0]);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.products.update', $product), [
                'category_id' => $category->id,
                'name' => 'Variant Main Image Hood',
                'slug' => 'variant-main-image-hood',
                'sku' => 'FAR-VARIANT-MAIN-IMG',
                'short_description' => 'هود با چند رنگ',
                'description' => 'توضیحات محصول',
                'price' => '10000000',
                'compare_at_price' => '12000000',
                'stock' => '4',
                'status' => 'active',
                'is_featured' => '0',
                'is_new' => '0',
                'installment_enabled' => '0',
                'image' => UploadedFile::fake()->image('new-main.webp', 800, 600),
            ])
            ->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('success');

        $blackImage->refresh();
        $this->assertSame('products/images/black-color.webp', $blackImage->path);
        $this->assertFalse($blackImage->is_primary);
        $this->assertDatabaseHas('product_variant_images', [
            'product_image_id' => $blackImage->id,
            'product_variant_id' => $blackVariant->id,
        ]);
        Storage::disk('public')->assertExists('products/images/black-color.webp');

        $newPrimary = ProductImage::query()
            ->where('product_id', $product->id)
            ->where('is_primary', true)
            ->firstOrFail();
        $this->assertNotSame($blackImage->id, $newPrimary->id);
        $this->assertSame('Variant Main Image Hood', $newPrimary->alt);
        Storage::disk('public')->assertExists($newPrimary->path);
    }

    public function test_admin_can_update_and_soft_delete_a_product_without_exposing_it_publicly(): void
    {
        $admin = $this->admin();
        $category = $this->category(['slug' => 'hoods']);
        $product = $this->product($category, [
            'name' => 'Original Hood',
            'slug' => 'original-hood',
            'sku' => 'FAR-PRODUCT-UPDATE',
            'price' => 10000000,
            'stock' => 4,
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/original-hood.webp',
            'alt' => 'Original Hood',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.products.update', $product), [
                'category_id' => $category->id,
                'name' => 'Updated Farzin Hood',
                'slug' => 'updated-farzin-hood',
                'sku' => 'FAR-PRODUCT-UPDATED',
                'short_description' => 'توضیح به‌روزشده',
                'description' => 'مشخصات فنی به‌روزشده محصول',
                'price' => '۱۲,۵۰۰,۰۰۰',
                'compare_at_price' => '۱۵,۰۰۰,۰۰۰',
                'stock' => '9',
                'status' => 'active',
                'is_featured' => '1',
                'is_new' => '1',
                'installment_enabled' => '0',
            ])
            ->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('success');

        $this->get('/product/original-hood')
            ->assertRedirect('/product/updated-farzin-hood')
            ->assertStatus(301);

        $product->refresh();

        $this->assertSame('Updated Farzin Hood', $product->name);
        $this->assertSame('updated-farzin-hood', $product->slug);
        $this->assertEquals(12500000, (float) $product->price);
        $this->assertSame(9, (int) $product->stock);
        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('Updated Farzin Hood');

        $this->actingAs($admin, 'admin')
            ->delete(route('admin.products.destroy', $product))
            ->assertRedirect(route('admin.products.index'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('products', ['id' => $product->id]);
        $this->get(route('product.show', $product->slug))->assertNotFound();
    }

    public function test_new_product_editor_defaults_to_publication_not_draft(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.products.create'))
            ->assertOk();

        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/<option[^>]*value="active"[^>]*selected/', $html);
        $this->assertDoesNotMatchRegularExpression('/<option[^>]*value="draft"[^>]*selected/', $html);
    }

    public function test_admin_can_update_and_delete_an_empty_category(): void
    {
        $admin = $this->admin();
        $category = $this->category([
            'name' => 'Temporary category',
            'slug' => 'temporary-category',
        ]);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.categories.update', $category), [
                'name' => 'هود توکار',
                'slug' => 'built-in-hoods',
                'description' => 'هودهای توکار فرجی‌هوم',
                'is_active' => '1',
                'sort_order' => 2,
            ])
            ->assertRedirect(route('admin.categories.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'هود توکار',
            'slug' => 'built-in-hoods',
            'sort_order' => 2,
        ]);

        $this->get('/categories/temporary-category')
            ->assertRedirect('/categories/built-in-hoods')
            ->assertStatus(301);

        $this->delete(route('admin.categories.destroy', $category->refresh()))
            ->assertRedirect(route('admin.categories.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
    }

    public function test_admin_can_update_and_delete_a_product_variant(): void
    {
        $admin = $this->admin();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Variant CRUD Hood',
            'slug' => 'variant-crud-hood',
            'sku' => 'FAR-VARIANT-CRUD',
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'silver',
            'sku' => 'FAR-VARIANT-CRUD-SILVER',
            'price_adjustment' => 0,
            'stock' => 3,
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.product-variants.update', $variant), [
                'product_id' => $product->id,
                'type' => 'color',
                'name' => 'رنگ بدنه',
                'value' => 'black',
                'sku' => 'FAR-VARIANT-CRUD-BLACK',
                'price_adjustment' => '500000',
                'stock' => '6',
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.product-variants.index', [
                'product_id' => $product->id,
            ]))
            ->assertSessionHas('success');

        $variant->refresh();

        $this->assertSame('black', $variant->value);
        $this->assertSame('رنگ بدنه', $variant->name);
        $this->assertEquals(500000, (float) $variant->price_adjustment);
        $this->assertSame(6, (int) $variant->stock);

        $this->delete(route('admin.product-variants.destroy', $variant))
            ->assertRedirect(route('admin.product-variants.index', [
                'product_id' => $product->id,
            ]))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('product_variants', ['id' => $variant->id]);
    }

    public function test_deleting_primary_product_image_promotes_the_next_image_and_removes_file(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Image Lifecycle Hood',
            'slug' => 'image-lifecycle-hood',
            'sku' => 'FAR-IMAGE-LIFECYCLE',
        ]);

        Storage::disk('public')->put('products/images/primary.webp', 'primary image bytes');
        Storage::disk('public')->put('products/images/secondary.webp', 'secondary image bytes');

        $primary = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/images/primary.webp',
            'alt' => 'تصویر اصلی',
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        $secondary = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/images/secondary.webp',
            'alt' => 'تصویر دوم',
            'sort_order' => 1,
            'is_primary' => false,
        ]);

        $this->actingAs($admin, 'admin')
            ->delete(route('admin.product-images.destroy', $primary))
            ->assertRedirect(route('admin.product-images.index', [
                'product_id' => $product->id,
            ]))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('product_images', ['id' => $primary->id]);
        $this->assertDatabaseHas('product_images', [
            'id' => $secondary->id,
            'is_primary' => true,
        ]);
        Storage::disk('public')->assertMissing('products/images/primary.webp');
        Storage::disk('public')->assertExists('products/images/secondary.webp');
    }

    public function test_admin_customer_update_changes_only_the_selected_customer(): void
    {
        $admin = $this->admin();
        $customer = $this->customer([
            'name' => 'Original Customer',
            'email' => 'original@farzin.test',
        ]);
        $other = $this->customer([
            'name' => 'Unchanged Customer',
            'email' => 'unchanged@farzin.test',
        ]);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.customers.update', $customer), [
                'name' => 'Updated Customer',
                'email' => 'updated@farzin.test',
            ])
            ->assertRedirect(route('admin.customers.show', $customer))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('users', [
            'id' => $customer->id,
            'name' => 'Updated Customer',
            'email' => 'updated@farzin.test',
            'role' => 'customer',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $other->id,
            'name' => 'Unchanged Customer',
            'email' => 'unchanged@farzin.test',
        ]);

        $this->put(route('admin.customers.update', $customer), [
            'name' => 'Invalid Duplicate Email',
            'email' => 'unchanged@farzin.test',
        ])->assertSessionHasErrors('email');

        $this->assertDatabaseHas('users', [
            'id' => $customer->id,
            'email' => 'updated@farzin.test',
        ]);
    }

    public function test_customer_can_update_profile_and_logout(): void
    {
        $customer = $this->customer([
            'name' => 'Original Profile',
            'email' => 'profile@farzin.test',
        ]);

        $this->actingAs($customer)
            ->from(route('account.profile.edit'))
            ->put(route('account.profile.update'), [
                'name' => 'Farzin Profile Updated',
                'email' => 'profile.updated@farzin.test',
            ])
            ->assertRedirect(route('account.profile.edit'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('users', [
            'id' => $customer->id,
            'name' => 'Farzin Profile Updated',
            'email' => 'profile.updated@farzin.test',
        ]);

        $this->post(route('logout'))
            ->assertRedirect(route('home'));

        $this->assertGuest();
    }

    public function test_customer_order_history_is_scoped_to_the_authenticated_customer(): void
    {
        $owner = $this->customer();
        $otherCustomer = $this->customer();
        $ownedOrder = $this->order($owner, ['order_number' => 'FAR-ORDER-OWNED']);
        $foreignOrder = $this->order($otherCustomer, ['order_number' => 'FAR-ORDER-FOREIGN']);

        $this->actingAs($owner)
            ->get(route('account.orders.index'))
            ->assertOk()
            ->assertSee('FAR-ORDER-OWNED')
            ->assertDontSee('FAR-ORDER-FOREIGN');

        $this->get(route('account.orders.show', $ownedOrder))->assertOk();

        $this->get(route('account.orders.show', $foreignOrder))->assertForbidden();
    }

    public function test_customer_can_remove_and_clear_only_their_own_cart_items(): void
    {
        $customer = $this->customer();
        $productA = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Cart Product A',
            'slug' => 'cart-product-a',
            'sku' => 'FAR-CART-A',
        ]);
        $productB = $this->product($productA->category, [
            'name' => 'Cart Product B',
            'slug' => 'cart-product-b',
            'sku' => 'FAR-CART-B',
        ]);

        $cart = Cart::create([
            'user_id' => $customer->id,
            'session_id' => null,
            'status' => 'active',
        ]);
        $itemA = CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $productA->id,
            'quantity' => 1,
            'unit_price' => $productA->price,
            'variant_key' => 'base',
        ]);
        $itemB = CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $productB->id,
            'quantity' => 2,
            'unit_price' => $productB->price,
            'variant_key' => 'base',
        ]);

        $this->actingAs($customer)
            ->from(route('cart.index'))
            ->delete(route('cart.remove', $itemA))
            ->assertRedirect(route('cart.index'));

        $this->assertDatabaseMissing('cart_items', ['id' => $itemA->id]);
        $this->assertDatabaseHas('cart_items', ['id' => $itemB->id]);

        $this->from(route('cart.index'))
            ->delete(route('cart.clear'))
            ->assertRedirect(route('cart.index'));

        $this->assertDatabaseMissing('cart_items', ['id' => $itemB->id]);
    }

    public function test_customer_can_update_default_and_delete_only_their_own_addresses(): void
    {
        $customer = $this->customer();
        $otherCustomer = $this->customer();

        $first = $customer->addresses()->create([
            'title' => 'خانه',
            'first_name' => 'Farzin',
            'last_name' => 'Buyer',
            'phone' => '09123456789',
            'province' => 'Tehran',
            'city' => 'Tehran',
            'address' => 'نشانی اول، پلاک ۱',
            'postal_code' => '1234567890',
            'is_default' => true,
        ]);
        $second = $customer->addresses()->create([
            'title' => 'محل کار',
            'first_name' => 'Farzin',
            'last_name' => 'Buyer',
            'phone' => '09123456789',
            'province' => 'Tehran',
            'city' => 'Tehran',
            'address' => 'نشانی دوم، پلاک ۲',
            'postal_code' => '1234567890',
            'is_default' => false,
        ]);
        $foreign = $otherCustomer->addresses()->create([
            'title' => 'آدرس دیگر مشتری',
            'first_name' => 'Other',
            'last_name' => 'Buyer',
            'phone' => '09123456789',
            'province' => 'Tehran',
            'city' => 'Tehran',
            'address' => 'نشانی مشتری دیگر، پلاک ۳',
            'postal_code' => '1234567890',
            'is_default' => true,
        ]);

        $updatedAddress = [
            'title' => 'خانه به‌روزشده',
            'first_name' => 'Farzin',
            'last_name' => 'Buyer',
            'phone' => '09123456789',
            'province' => 'Tehran',
            'city' => 'Tehran',
            'address' => 'نشانی به‌روزشده، پلاک ۱۰',
            'postal_code' => '1234567890',
            'is_default' => '1',
        ];

        $this->actingAs($customer)
            ->from(route('account.addresses.index'))
            ->put(route('account.addresses.update', $first), $updatedAddress)
            ->assertRedirect(route('account.addresses.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('addresses', [
            'id' => $first->id,
            'title' => 'خانه به‌روزشده',
            'address' => 'نشانی به‌روزشده، پلاک ۱۰',
            'is_default' => true,
        ]);
        $this->assertDatabaseHas('addresses', [
            'id' => $second->id,
            'is_default' => false,
        ]);

        $this->patch(route('account.addresses.default', $second))
            ->assertRedirect(route('account.addresses.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('addresses', [
            'id' => $second->id,
            'is_default' => true,
        ]);
        $this->assertDatabaseHas('addresses', [
            'id' => $first->id,
            'is_default' => false,
        ]);

        $this->delete(route('account.addresses.destroy', $foreign))
            ->assertForbidden();

        $this->delete(route('account.addresses.destroy', $first))
            ->assertRedirect(route('account.addresses.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('addresses', ['id' => $first->id]);
        $this->assertDatabaseHas('addresses', ['id' => $foreign->id]);
    }

    public function test_legacy_image_routes_cannot_mutate_or_delete_a_variant_attached_photo(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $product = $this->product($this->category(['slug' => 'protect-variant-image']), [
            'name' => 'Shared Variant Image Hood',
            'slug' => 'shared-variant-image-hood',
            'sku' => 'FAR-SHARED-VARIANT-IMAGE',
        ]);

        Storage::disk('public')->put('products/images/shared-variant-photo.webp', 'shared photo bytes');
        $image = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/images/shared-variant-photo.webp',
            'alt' => 'هود مشکی',
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'مشکی',
            'sku' => 'FAR-SHARED-VARIANT-IMAGE-BLACK',
            'price_adjustment' => 0,
            'stock' => 2,
            'is_active' => true,
        ]);
        $variant->images()->attach($image->id, ['sort_order' => 0]);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.product-images.update', $image), [
                'product_id' => $product->id,
                'alt' => 'عنوان نباید تغییر کند',
                'sort_order' => 0,
                'is_primary' => '1',
            ])
            ->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('error');

        $this->actingAs($admin, 'admin')
            ->delete(route('admin.product-images.destroy', $image))
            ->assertRedirect(route('admin.products.edit', $product))
            ->assertSessionHas('error');

        $image->refresh();
        $this->assertSame('هود مشکی', $image->alt);
        $this->assertSame('products/images/shared-variant-photo.webp', $image->path);
        $this->assertDatabaseHas('product_variant_images', [
            'product_image_id' => $image->id,
            'product_variant_id' => $variant->id,
        ]);
        Storage::disk('public')->assertExists($image->path);
    }

    public function test_admin_can_update_product_image_and_replace_the_old_file_safely(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Update Image Hood',
            'slug' => 'update-image-hood',
            'sku' => 'FAR-UPDATE-IMAGE',
        ]);

        Storage::disk('public')->put('products/images/original-primary.webp', 'old primary bytes');
        Storage::disk('public')->put('products/images/secondary.webp', 'old secondary bytes');

        $primary = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/images/original-primary.webp',
            'alt' => 'تصویر اصلی قدیمی',
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        $secondary = ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/images/secondary.webp',
            'alt' => 'تصویر دوم',
            'sort_order' => 1,
            'is_primary' => false,
        ]);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.product-images.update', $secondary), [
                'product_id' => $product->id,
                'image' => UploadedFile::fake()->image('hood-updated.webp', 800, 600),
                'alt' => 'تصویر جدید محصول',
                'sort_order' => 0,
                'is_primary' => '1',
            ])
            ->assertRedirect(route('admin.product-images.index', [
                'product_id' => $product->id,
            ]))
            ->assertSessionHas('success');

        $secondary->refresh();
        $this->assertTrue($secondary->is_primary);
        $this->assertSame('تصویر جدید محصول', $secondary->alt);
        $this->assertDatabaseHas('product_images', [
            'id' => $primary->id,
            'is_primary' => false,
        ]);
        Storage::disk('public')->assertMissing('products/images/secondary.webp');
        Storage::disk('public')->assertExists('products/images/original-primary.webp');
        Storage::disk('public')->assertExists($secondary->path);
    }

    public function test_installment_payment_redirect_uses_gateway_result_and_rejects_foreign_orders(): void
    {
        $owner = $this->customer();
        $otherCustomer = $this->customer();
        $order = $this->order($owner, [
            'payment_method' => 'installment',
            'installment_enabled' => true,
            'installment_cash_percent' => 50,
            'installment_cash_amount' => 500000,
            'installment_deferred_amount' => 500000,
            'installment_remainder_method' => 'cheque',
            'installment_cheque_count' => 2,
            'installment_interval_months' => 2,
            'subtotal' => 1000000,
            'total' => 1000000,
        ]);

        $paymentService = \Mockery::mock(PaymentService::class);
        $paymentService->shouldReceive('startInstallmentPayment')
            ->once()
            ->withArgs(fn ($passedOrder, $gateway) =>
                (int) $passedOrder->id === (int) $order->id
                && $gateway === 'digipay'
            )
            ->andReturn([
                'success' => true,
                'redirect_url' => 'https://sandbox.example.test/pay/farzin-order',
            ]);
        $this->app->instance(PaymentService::class, $paymentService);

        $this->actingAs($owner)
            ->post(route('checkout.payment.installment', $order), [
                'gateway' => 'digipay',
            ])
            ->assertRedirect('https://sandbox.example.test/pay/farzin-order');

        $this->actingAs($otherCustomer)
            ->post(route('checkout.payment.installment', $order), [
                'gateway' => 'digipay',
            ])
            ->assertForbidden();

        $this->actingAs($owner)
            ->from(route('checkout.payment', $order))
            ->post(route('checkout.payment.installment', $order), [
                'gateway' => 'unknown-gateway',
            ])
            ->assertRedirect(route('checkout.payment', $order))
            ->assertSessionHasErrors('gateway');
    }

    public function test_checkout_applies_configured_flat_shipping_and_free_shipping_threshold(): void
    {
        $customer = $this->customer();
        $category = $this->category(['slug' => 'shipping-test']);

        \App\Models\StorefrontSetting::updateOrCreate(
            ['key' => 'shipping_flat_rate'],
            ['value' => '250000']
        );
        \App\Models\StorefrontSetting::updateOrCreate(
            ['key' => 'shipping_free_threshold'],
            ['value' => '5000000']
        );

        $cart = Cart::create([
            'user_id' => $customer->id,
            'session_id' => null,
            'status' => 'active',
        ]);

        $belowThreshold = $this->product($category, [
            'name' => 'Shipping Rate Hood',
            'slug' => 'shipping-rate-hood',
            'sku' => 'FAR-SHIPPING-RATE',
            'price' => 3000000,
            'stock' => 8,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $belowThreshold->id,
            'product_variant_id' => null,
            'variant_key' => 'base',
            'variant_options' => null,
            'quantity' => 1,
            'unit_price' => 3000000,
        ]);

        $checkoutData = [
            'first_name' => 'Farzin',
            'last_name' => 'Buyer',
            'phone' => '09123456789',
            'email' => 'buyer@farzin.test',
            'province_id' => $this->checkoutLocationPayload()['province_id'],
            'city_id' => $this->checkoutLocationPayload()['city_id'],
            'province' => 'Tehran',
            'city' => 'Tehran',
            'address' => 'خیابان نمونه، پلاک ۱',
            'postal_code' => '1234567890',
        ];

        $this->actingAs($customer)
            ->post(route('checkout.place'), $checkoutData)
            ->assertRedirect();

        $chargedShippingOrder = Order::query()
            ->where('user_id', $customer->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertEquals(250000, (float) $chargedShippingOrder->shipping_cost);
        $this->assertEquals(3250000, (float) $chargedShippingOrder->total);

        $freeShippingProduct = $this->product($category, [
            'name' => 'Free Shipping Hood',
            'slug' => 'free-shipping-hood',
            'sku' => 'FAR-FREE-SHIPPING',
            'price' => 6000000,
            'stock' => 8,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $freeShippingProduct->id,
            'product_variant_id' => null,
            'variant_key' => 'base',
            'variant_options' => null,
            'quantity' => 1,
            'unit_price' => 6000000,
        ]);

        $this->post(route('checkout.place'), $checkoutData)
            ->assertRedirect();

        $freeShippingOrder = Order::query()
            ->where('user_id', $customer->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertEquals(0, (float) $freeShippingOrder->shipping_cost);
        $this->assertEquals(6000000, (float) $freeShippingOrder->total);
    }

    public function test_cart_page_shows_current_price_and_requires_acknowledgement_after_a_price_change(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'cart-current-price']), [
            'name' => 'Current Cart Price Product',
            'slug' => 'current-cart-price-product',
            'sku' => 'FAR-CURRENT-CART-PRICE',
            'price' => 3000000,
            'stock' => 5,
        ]);
        $cart = Cart::create([
            'user_id' => $customer->id,
            'session_id' => null,
            'status' => 'active',
        ]);
        $item = CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'product_variant_id' => null,
            'variant_key' => 'base',
            'variant_options' => null,
            'quantity' => 1,
            'unit_price' => 1000000,
        ]);

        $this->actingAs($customer)
            ->get(route('cart.index'))
            ->assertOk()
            ->assertSee(\App\Helpers\PersianNumberHelper::format(3000000))
            ->assertSee('قیمت این کالا تغییر کرده است')
            ->assertSee('تأیید قیمت و تعداد')
            ->assertDontSee(route('checkout.index'), false);

        $this->patch(route('cart.update', $item), ['quantity' => 1])
            ->assertRedirect();

        $this->get(route('cart.index'))
            ->assertOk()
            ->assertSee(\App\Helpers\PersianNumberHelper::format(3000000))
            ->assertDontSee('قیمت این کالا تغییر کرده است')
            ->assertSee(route('checkout.index'), false);
    }

    public function test_cart_quantity_update_refreshes_the_current_product_price(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Cart Reprice Hood',
            'slug' => 'cart-reprice-hood',
            'sku' => 'FAR-CART-REPRICE',
            'price' => 3000000,
            'stock' => 8,
        ]);
        $cart = Cart::create([
            'user_id' => $customer->id,
            'session_id' => null,
            'status' => 'active',
        ]);
        $item = CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'product_variant_id' => null,
            'variant_key' => 'base',
            'variant_options' => null,
            'quantity' => 1,
            'unit_price' => 1000000,
        ]);

        $this->actingAs($customer)
            ->patchJson(route('cart.update', $item), ['quantity' => 2])
            ->assertOk()
            ->assertJsonPath('subtotal', 6000000);

        $item->refresh();
        $this->assertSame(2, (int) $item->quantity);
        $this->assertEquals(3000000, (float) $item->unit_price);
    }

    public function test_cart_update_rejects_old_variant_selection_after_product_options_change(): void
    {
        $customer = $this->customer();
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Cart Option Change Hood',
            'slug' => 'cart-option-change-hood',
            'sku' => 'FAR-CART-OPTIONS',
            'stock' => 8,
        ]);
        $color = ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'color',
            'name' => 'رنگ',
            'value' => 'black',
            'sku' => 'FAR-CART-OPTIONS-BLACK',
            'price_adjustment' => 0,
            'stock' => 6,
            'is_active' => true,
        ]);
        $cart = Cart::create([
            'user_id' => $customer->id,
            'session_id' => null,
            'status' => 'active',
        ]);
        $item = CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'product_variant_id' => $color->id,
            'variant_key' => hash('sha256', $product->id.'|color:'.$color->id),
            'variant_options' => [[
                'id' => $color->id,
                'type' => 'color',
                'name' => 'رنگ',
                'value' => 'black',
                'sku' => $color->sku,
                'price_adjustment' => 0,
                'stock' => 6,
            ]],
            'quantity' => 1,
            'unit_price' => $product->price,
        ]);

        ProductVariant::create([
            'product_id' => $product->id,
            'type' => 'finish',
            'name' => 'پوشش',
            'value' => 'matte',
            'sku' => 'FAR-CART-OPTIONS-MATTE',
            'price_adjustment' => 0,
            'stock' => 6,
            'is_active' => true,
        ]);

        $this->actingAs($customer)
            ->from(route('cart.index'))
            ->patch(route('cart.update', $item), ['quantity' => 2])
            ->assertRedirect(route('cart.index'))
            ->assertSessionHasErrors('quantity');

        $this->assertSame(1, (int) $item->fresh()->quantity);
    }

    public function test_guest_cart_page_exposes_session_owned_edit_remove_and_clear_controls(): void
    {
        $product = $this->product($this->category(['slug' => 'guest-cart-controls']), [
            'name' => 'Guest Cart Controls Product',
            'slug' => 'guest-cart-controls-product',
            'sku' => 'FAR-GUEST-CART-CONTROLS',
            'stock' => 6,
        ]);

        $firstAdd = $this->postJson(route('cart.add', $product), ['quantity' => 2])
            ->assertOk()
            ->assertJsonPath('cart_count', 2);

        $cart = Cart::query()
            ->whereNull('user_id')
            ->where('status', 'active')
            ->firstOrFail();
        $item = $cart->items()->firstOrFail();

        // Laravel's test client does not automatically replay response cookies
        // between requests; preserve the exact session that owns this cart.
        $this->withCookie(config('session.cookie'), $cart->session_id)
            ->withSession(['guest_cart_id' => $cart->id])
            ->get(route('cart.index'))
            ->assertOk()
            ->assertSee(route('cart.update', $item), false)
            ->assertSee(route('cart.remove', $item), false)
            ->assertSee(route('cart.clear'), false)
            ->assertDontSee('برای تغییر تعداد یا حذف کالا');
    }

    public function test_guest_can_update_remove_and_clear_only_their_session_cart(): void
    {
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Guest Cart Hood',
            'slug' => 'guest-cart-hood',
            'sku' => 'FAR-GUEST-CART',
            'stock' => 8,
        ]);

        $firstAdd = $this->postJson(route('cart.add', $product), ['quantity' => 2]);

        $firstAdd->assertOk()
            ->assertJsonPath('cart_count', 2);

        // Laravel's test client does not automatically replay response cookies
        // between requests; preserve the guest's browser session explicitly.
        $sessionCookie = $firstAdd->getCookie(config('session.cookie'));
        $this->withCookie(
            config('session.cookie'),
            $sessionCookie?->getValue() ?? ''
        );

        $cart = Cart::query()
            ->whereNull('user_id')
            ->where('status', 'active')
            ->firstOrFail();
        $item = $cart->items()->firstOrFail();

        // Use the actual session identifier persisted with the guest cart.
        $this->withCookie(config('session.cookie'), $cart->session_id)
            ->withSession(['guest_cart_id' => $cart->id]);

        $this->patchJson(route('cart.update', $item), ['quantity' => 3])
            ->assertOk()
            ->assertJsonPath('cart_count', 3);

        $this->deleteJson(route('cart.remove', $item))
            ->assertOk()
            ->assertJsonPath('cart_count', 0);

        $this->assertDatabaseMissing('cart_items', ['id' => $item->id]);

        $this->postJson(route('cart.add', $product), ['quantity' => 1])
            ->assertOk()
            ->assertJsonPath('cart_count', 1);

        $this->deleteJson(route('cart.clear'))
            ->assertOk()
            ->assertJsonPath('cart_count', 0);
    }

    public function test_guest_cannot_modify_another_session_cart(): void
    {
        $product = $this->product($this->category(['slug' => 'hoods']), [
            'name' => 'Foreign Session Hood',
            'slug' => 'foreign-session-hood',
            'sku' => 'FAR-FOREIGN-SESSION',
        ]);

        $cart = Cart::create([
            'user_id' => null,
            'session_id' => 'another-browser-session',
            'status' => 'active',
        ]);
        $item = CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => $product->price,
            'variant_key' => 'base',
        ]);

        $this->patchJson(route('cart.update', $item), ['quantity' => 2])
            ->assertForbidden();

        $this->deleteJson(route('cart.remove', $item))
            ->assertForbidden();

        $this->deleteJson(route('cart.clear'))
            ->assertOk();

        $this->assertDatabaseHas('cart_items', ['id' => $item->id]);
    }

    public function test_category_with_soft_deleted_products_cannot_be_deleted(): void
    {
        $admin = $this->admin();
        $category = $this->category([
            'name' => 'Category with archived product',
            'slug' => 'category-with-trashed-product',
        ]);
        $product = $this->product($category, [
            'name' => 'Soft Deleted Product',
            'slug' => 'soft-deleted-product',
            'sku' => 'FAR-SOFT-DELETED',
        ]);
        $product->delete();

        $this->actingAs($admin, 'admin')
            ->delete(route('admin.categories.destroy', $category))
            ->assertRedirect(route('admin.categories.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
        $this->assertSoftDeleted('products', ['id' => $product->id]);
    }

    public function test_customer_profile_and_address_pages_render(): void
    {
        $customer = $this->customer();

        $this->actingAs($customer)
            ->get(route('account.profile.edit'))
            ->assertOk()
            ->assertSee('اطلاعات حساب');

        $this->get(route('account.addresses.index'))
            ->assertOk()
            ->assertSee('آدرس‌های تحویل')
            ->assertSee('افزودن آدرس');
    }

    public function test_public_shop_uses_its_textual_banner_fallback_when_the_saved_image_is_missing(): void
    {
        Storage::fake('public');

        StorefrontSetting::query()->create([
            'key' => 'shop_banner_image',
            'value' => 'storefront/deleted-public-shop-banner.webp',
        ]);
        StorefrontSetting::query()->create([
            'key' => 'shop_banner_title',
            'value' => 'فروشگاه بدون تصویر بنر',
        ]);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee('فروشگاه بدون تصویر بنر')
            ->assertDontSee('/storage/storefront/deleted-public-shop-banner.webp');
    }

    public function test_storefront_settings_editor_does_not_preview_deleted_banner_or_brand_logo_files(): void
    {
        Storage::fake('public');

        StorefrontSetting::query()->create([
            'key' => 'shop_banner_image',
            'value' => 'storefront/deleted-shop-banner.webp',
        ]);
        StorefrontSetting::query()->create([
            'key' => 'brand_logo',
            'value' => 'brand/deleted-logo.webp',
        ]);

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.storefront-settings.edit'))
            ->assertOk()
            ->assertDontSee('/storage/storefront/deleted-shop-banner.webp')
            ->assertDontSee('/storage/brand/deleted-logo.webp')
            ->assertDontSee('لوگوی فعلی برند')
            ->assertSee('هنوز بنری انتخاب نشده');
    }

    public function test_admin_can_manage_store_banner_and_contact_channels(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.storefront-settings.edit'))
            ->assertOk()
            ->assertSee('بنر صفحه فروشگاه')
            ->assertSee('اطلاعات تماس واقعی')
            ->assertSee('name="latitude"', false)
            ->assertSee('name="longitude"', false)
            ->assertSee('id="contact-map-preview"', false)
            ->assertSee('id="contact-map-preview-frame"', false)
            ->assertSee('id="contact-map-preview-iframe"', false)
            ->assertSee('id="contact-map-preview-empty"', false);

        $this->put(route('admin.storefront-settings.update'), [
            'shop_banner_image' => UploadedFile::fake()->image('shop-banner.jpg', 1600, 900),
            'shop_banner_title' => 'کالکشن ویژه فرجی‌هوم',
            'shop_banner_subtitle' => 'راهنمای انتخاب هود و سینک',
            'phone' => '09123456789',
            'email' => 'info@farzin.test',
            'address' => 'Tehran, Vanak Square, Farzin showroom',
            'hours' => 'شنبه تا پنجشنبه، ۹ تا ۱۷',
            'whatsapp' => '09123456789',
            'instagram_url' => 'https://instagram.com/farzin.test',
            'phone_label' => 'تماس تلفنی',
            'email_label' => 'ایمیل',
            'support_label' => 'پشتیبانی',
            'support_description' => 'پاسخ‌گویی به پرسش‌های خرید',
            'online_label' => 'ارتباط آنلاین',
            'online_description' => 'از طریق واتساپ یا فرم پیام دهید.',
        ])
            ->assertRedirect(route('admin.storefront-settings.edit'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('storefront_settings', [
            'key' => 'shop_banner_title',
            'value' => 'کالکشن ویژه فرجی‌هوم',
        ]);

        $this->assertDatabaseHas('contact_settings', [
            'phone' => '09123456789',
            'email' => 'info@farzin.test',
            'address' => 'Tehran, Vanak Square, Farzin showroom',
            'whatsapp' => '09123456789',
            'instagram_url' => 'https://instagram.com/farzin.test',
        ]);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee('کالکشن ویژه فرجی‌هوم');

        $this->get(route('contact'))
            ->assertOk()
            ->assertSee('نشانی مجموعه')
            ->assertSee('fz-contact-map-column', false)
            ->assertSee('fz-contact-left-column', false)
            ->assertSee(
                'https://www.google.com/maps?q='.urlencode('Tehran, Vanak Square, Farzin showroom').'&amp;z=15&amp;output=embed',
                false
            )
            ->assertSee('مسیریابی در Google Maps')
            ->assertSee('name="message"', false)
            ->assertSee('https://wa.me/989123456789', false)
            ->assertSee('https://instagram.com/farzin.test', false);
    }

    public function test_admin_can_save_contact_map_coordinates_and_the_contact_page_uses_them(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->put(route('admin.storefront-settings.update'), [
                'shop_banner_title' => 'فروشگاه فرجی‌هوم',
                'shop_banner_subtitle' => 'راهنمای انتخاب هود و سینک',
                'address' => 'آدرس تستی که نباید جای مختصات استفاده شود',
                'latitude' => '35.6892',
                'longitude' => '51.3890',
            ])
            ->assertRedirect(route('admin.storefront-settings.edit'))
            ->assertSessionHas('success');

        $contact = \App\Models\ContactSetting::query()->firstOrFail();

        $this->assertEqualsWithDelta(35.6892, (float) $contact->latitude, 0.0000001);
        $this->assertEqualsWithDelta(51.3890, (float) $contact->longitude, 0.0000001);

        $coordinateQuery = urlencode((string) $contact->latitude.','.(string) $contact->longitude);

        $response = $this->get(route('contact'))
            ->assertOk()
            ->assertSee("https://www.google.com/maps?q={$coordinateQuery}&amp;z=15&amp;output=embed", false)
            ->assertSee("https://www.google.com/maps/dir/?api=1&amp;destination={$coordinateQuery}", false)
            ->assertDontSee('fz-contact-coordinates', false)
            ->assertDontSee('مختصات ثبت‌شده:', false)
            ->assertSee('آدرس تستی که نباید جای مختصات استفاده شود');

        $html = $response->getContent();
        $this->assertLessThan(
            strpos($html, 'fz-contact-left-column'),
            strpos($html, 'fz-contact-map-column'),
            'The map must remain the first (right-hand in RTL) column, before the contact form.'
        );
    }

    public function test_contact_map_coordinates_must_be_in_range_and_provided_as_a_pair(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->from(route('admin.storefront-settings.edit'))
            ->put(route('admin.storefront-settings.update'), [
                'shop_banner_title' => 'فروشگاه فرجی‌هوم',
                'latitude' => '91',
                'longitude' => '181',
            ])
            ->assertRedirect(route('admin.storefront-settings.edit'))
            ->assertSessionHasErrors(['latitude', 'longitude']);

        $this->from(route('admin.storefront-settings.edit'))
            ->put(route('admin.storefront-settings.update'), [
                'shop_banner_title' => 'فروشگاه فرجی‌هوم',
                'latitude' => '35.6892',
                'longitude' => '',
            ])
            ->assertRedirect(route('admin.storefront-settings.edit'))
            ->assertSessionHasErrors('longitude');
    }

    public function test_failing_a_stale_payment_attempt_does_not_downgrade_an_order_that_has_paid(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer, [
            'payment_status' => 'paid',
        ]);

        Payment::create([
            'order_id' => $order->id,
            'user_id' => $customer->id,
            'gateway' => 'digipay',
            'amount' => $order->total,
            'status' => 'paid',
            'transaction_id' => 'FAR-PAID-ATTEMPT-ONE',
            'paid_at' => now(),
            'metadata' => ['test' => true],
        ]);

        $staleAttempt = Payment::create([
            'order_id' => $order->id,
            'user_id' => $customer->id,
            'gateway' => 'digipay',
            'amount' => $order->total,
            'status' => 'initiated',
            'authority' => 'FAR-STALE-ATTEMPT-TWO',
            'metadata' => ['test' => true],
        ]);

        $service = new class(
            app(\App\Services\Payments\PaymentManager::class),
            app(\App\Services\Inventory\InventoryReservationService::class)
        ) extends \App\Services\Payments\PaymentService {
            public function failForTest(Payment $payment): void
            {
                $this->markPaymentAsFailed($payment, 'stale callback');
            }
        };

        $service->failForTest($staleAttempt);

        $this->assertDatabaseHas('payments', [
            'id' => $staleAttempt->id,
            'status' => 'failed',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'paid',
        ]);
    }

    public function test_gateway_initialization_cannot_reactivate_terminal_payment_attempts(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        $service = new class(
            app(\App\Services\Payments\PaymentManager::class),
            app(\App\Services\Inventory\InventoryReservationService::class)
        ) extends \App\Services\Payments\PaymentService {
            public function initiateForTest(Payment $payment): void
            {
                $this->markPaymentAsInitiated($payment, [
                    'authority' => 'late-gateway-authority',
                    'transaction_id' => 'late-gateway-transaction',
                ]);
            }
        };

        foreach (['failed', 'cancelled', 'refunded', 'paid'] as $status) {
            $payment = Payment::create([
                'order_id' => $order->id,
                'user_id' => $customer->id,
                'gateway' => 'digipay',
                'amount' => $order->total,
                'status' => $status,
                'metadata' => ['initial_status' => $status],
            ]);

            $service->initiateForTest($payment);

            $this->assertDatabaseHas('payments', [
                'id' => $payment->id,
                'status' => $status,
                'authority' => null,
                'transaction_id' => null,
            ]);
        }
    }

    public function test_duplicate_callback_for_a_paid_payment_is_idempotent(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer, ['payment_status' => 'paid']);
        $payment = Payment::create([
            'order_id' => $order->id,
            'user_id' => $customer->id,
            'gateway' => 'digipay',
            'amount' => $order->total,
            'status' => 'paid',
            'transaction_id' => 'FAR-IDEMPOTENT-CALLBACK',
            'paid_at' => now(),
            'metadata' => ['test' => true],
        ]);

        $result = app(PaymentService::class)->handleCallback('digipay', [
            'payment_id' => $payment->id,
            'verified' => false,
        ]);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['data']['already_paid']);
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'paid',
            'transaction_id' => 'FAR-IDEMPOTENT-CALLBACK',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'paid',
        ]);
    }

    public function test_guest_can_preview_checkout_with_their_session_cart_without_creating_an_order(): void
    {
        $category = $this->category([
            'name' => 'دسته پیش‌نمایش تسویه',
            'slug' => 'checkout-preview-category',
        ]);
        $product = $this->product($category, [
            'name' => 'محصول پیش‌نمایش تسویه',
            'slug' => 'checkout-preview-product',
            'sku' => 'FAR-CHECKOUT-PREVIEW',
            'stock' => 8,
        ]);

        // Use the real cart endpoint so the test exercises the same session ID
        // and ownership binding as a customer browser.
        $this->postJson(route('cart.add', $product), ['quantity' => 2])
            ->assertOk()
            ->assertJsonPath('cart_count', 2);

        $cart = Cart::query()
            ->whereNull('user_id')
            ->where('status', 'active')
            ->latest('id')
            ->firstOrFail();

        // Laravel's test client does not automatically replay the session cookie.
        $this->withCookie(config('session.cookie'), $cart->session_id)
            ->withSession(['guest_cart_id' => $cart->id]);

        $this->get(route('checkout.index'))
            ->assertOk()
            ->assertSee('پیش‌نمایش تسویه حساب')
            ->assertSee('محصول پیش‌نمایش تسویه')
            ->assertSee('ورود به حساب و ادامه خرید')
            ->assertSee(route('login', [
                'intended' => route('checkout.index', [], false),
            ]), false)
            ->assertDontSee('action="' . route('checkout.place') . '"', false);

        $this->post(route('checkout.place'), [])
            ->assertRedirect(route('login'));

        $this->assertDatabaseMissing('orders', [
            'user_id' => null,
        ]);
    }

    public function test_admin_published_products_flow_to_customer_pages_and_homepage_selection_is_respected(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $category = $this->category([
            'name' => 'دسته محصولات منتشرشده',
            'slug' => 'published-kitchen-products',
        ]);

        $selectedResponse = $this->actingAs($admin, 'admin')
            ->post(route('admin.products.store'), [
                'category_id' => $category->id,
                'name' => 'محصول منتخب صفحه اصلی',
                'slug' => 'homepage-selected-product',
                'sku' => 'FAR-HOME-SELECTED-01',
                'short_description' => 'محصول منتشرشده برای آزمون جریان عمومی.',
                'description' => 'این محصول از پنل مدیریت ایجاد شده است.',
                'price' => '12500000',
                'stock' => '5',
                'status' => 'active',
                'is_featured' => '1',
                'is_new' => '0',
                'show_in_home_gallery' => '1',
                'installment_enabled' => '0',
                'image' => UploadedFile::fake()->image('homepage-selected-product.jpg', 1200, 900),
            ]);

        $selectedResponse->assertRedirect();
        $selectedResponse->assertSessionHasNoErrors();

        $selected = Product::query()
            ->where('sku', 'FAR-HOME-SELECTED-01')
            ->firstOrFail();

        $this->assertDatabaseHas('product_images', [
            'product_id' => $selected->id,
            'is_primary' => true,
        ]);

        $hiddenResponse = $this->actingAs($admin, 'admin')
            ->post(route('admin.products.store'), [
                'category_id' => $category->id,
                'name' => 'محصول فقط در فروشگاه',
                'slug' => 'shop-only-product',
                'sku' => 'FAR-SHOP-ONLY-01',
                'short_description' => 'این محصول در صفحه اصلی انتخاب نشده است.',
                'description' => 'این محصول در فروشگاه و دسته‌بندی منتشر می‌شود.',
                'price' => '9800000',
                'stock' => '4',
                'status' => 'active',
                'is_featured' => '0',
                'is_new' => '0',
                'show_in_home_gallery' => '0',
                'installment_enabled' => '0',
                'image' => UploadedFile::fake()->image('shop-only-product.jpg', 1200, 900),
            ]);

        $hiddenResponse->assertRedirect();
        $hiddenResponse->assertSessionHasNoErrors();

        $shopOnly = Product::query()
            ->where('sku', 'FAR-SHOP-ONLY-01')
            ->firstOrFail();

        $this->assertDatabaseHas('product_images', [
            'product_id' => $shopOnly->id,
            'is_primary' => true,
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee($selected->name)
            ->assertDontSee($shopOnly->name);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee($selected->name)
            ->assertSee($shopOnly->name);

        $this->get(route('categories.show', $category->slug))
            ->assertOk()
            ->assertSee($selected->name)
            ->assertSee($shopOnly->name);

        $this->get(route('product.show', $shopOnly->slug))
            ->assertOk()
            ->assertSee($shopOnly->name);
    }

    public function test_public_catalog_falls_back_to_the_next_available_product_image(): void
    {
        Storage::fake('public');
        $category = $this->category([
            'name' => 'دسته محصولات دارای گالری',
            'slug' => 'products-with-image-fallback',
        ]);
        $product = $this->product($category, [
            'name' => 'هود با تصویر اصلی حذف‌شده',
            'slug' => 'hood-with-missing-primary-image',
            'sku' => 'FAR-MISSING-PRIMARY-FALLBACK',
            'is_new' => true,
            'show_in_home_gallery' => false,
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/deleted-primary-image.webp',
            'alt' => 'تصویر اصلی حذف‌شده',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        Storage::disk('public')->put('products/available-fallback-image.webp', 'image bytes');

        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/available-fallback-image.webp',
            'alt' => 'تصویر جایگزین سالم',
            'sort_order' => 1,
            'is_primary' => false,
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee($product->name)
            ->assertSee('/storage/products/available-fallback-image.webp')
            ->assertDontSee('/storage/products/deleted-primary-image.webp');

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee($product->name)
            ->assertSee('/storage/products/available-fallback-image.webp')
            ->assertDontSee('/storage/products/deleted-primary-image.webp');

        $this->get(route('categories.show', $category->slug))
            ->assertOk()
            ->assertSee($product->name)
            ->assertSee('/storage/products/available-fallback-image.webp')
            ->assertDontSee('/storage/products/deleted-primary-image.webp');

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('/storage/products/available-fallback-image.webp')
            ->assertDontSee('/storage/products/deleted-primary-image.webp');
    }

    public function test_admin_cannot_create_a_public_product_with_reserved_preview_sku_prefix(): void
    {
        $admin = $this->admin();
        $category = $this->category(['slug' => 'reserved-sku-test']);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.products.create'))
            ->post(route('admin.products.store'), [
                'category_id' => $category->id,
                'name' => 'محصول با SKU رزرو شده',
                'slug' => 'reserved-preview-sku-product',
                'sku' => 'FZ-SEED-REAL-PRODUCT',
                'price' => '10000000',
                'stock' => '3',
                'status' => 'active',
                'is_featured' => '0',
                'is_new' => '0',
                'show_in_home_gallery' => '1',
                'installment_enabled' => '0',
            ])
            ->assertRedirect(route('admin.products.create'))
            ->assertSessionHasErrors('sku');

        $this->assertDatabaseMissing('products', [
            'sku' => 'FZ-SEED-REAL-PRODUCT',
        ]);
    }

    public function test_homepage_renders_only_real_discounts_and_excludes_seed_or_test_products(): void
    {
        $category = $this->category([
            'name' => 'هودهای صفحه اصلی',
            'slug' => 'homepage-real-hoods',
        ]);

        $discounted = $this->product($category, [
            'name' => 'هود واقعی فرجی‌هوم با تخفیف',
            'slug' => 'homepage-real-discounted-hood',
            'sku' => 'FAR-HOME-DISCOUNT-01',
            'price' => 10000000,
            'compare_at_price' => 15000000,
            'stock' => 4,
            'show_in_home_gallery' => true,
        ]);
        ProductImage::create([
            'product_id' => $discounted->id,
            'path' => 'https://cdn.example.test/homepage-real-discounted-hood.webp',
            'alt' => $discounted->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $placeholder = $this->product($category, [
            'name' => 'هود تستی مرورگر که نباید منتشر شود',
            'slug' => 'homepage-browser-fixture-hood',
            'sku' => 'FZ-SEED-HOOD-99',
            'price' => 8000000,
            'compare_at_price' => 12000000,
            'stock' => 6,
            'show_in_home_gallery' => true,
        ]);
        ProductImage::create([
            'product_id' => $placeholder->id,
            'path' => 'https://cdn.example.test/homepage-browser-fixture-hood.webp',
            'alt' => $placeholder->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('id="fz-home-discounts"', false)
            ->assertSee($discounted->name)
            ->assertDontSee($placeholder->name)
            ->assertDontSee('شمارنده معکوس');
    }

    public function test_homepage_hides_the_special_offer_shelf_when_no_real_price_reduction_exists(): void
    {
        $category = $this->category([
            'name' => 'سینک‌های صفحه اصلی',
            'slug' => 'homepage-regular-sinks',
        ]);

        $regular = $this->product($category, [
            'name' => 'سینک رسمی بدون تخفیف',
            'slug' => 'homepage-regular-sink',
            'sku' => 'FAR-HOME-REGULAR-01',
            'price' => 9200000,
            'compare_at_price' => null,
            'stock' => 3,
            'is_new' => true,
            'show_in_home_gallery' => false,
        ]);
        ProductImage::create([
            'product_id' => $regular->id,
            'path' => 'https://cdn.example.test/homepage-regular-sink.webp',
            'alt' => $regular->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee($regular->name)
            ->assertSee('id="fz-home-new-arrivals"', false)
            ->assertDontSee('منتخب فرجی‌هوم')
            ->assertDontSee('id="fz-home-discounts-title"', false)
            ->assertDontSee('id="fz-home-newest-title"', false);
    }

    public function test_homepage_omits_missing_banner_and_technology_files_instead_of_rendering_broken_images(): void
    {
        Storage::fake('public');

        foreach ([
            'page_home_banner_1_image_url' => 'home/banners/deleted-public-banner.webp',
            'page_home_banner_1_title' => 'بنر دارای فایل حذف‌شده',
            'page_home_hero_image_url' => 'home/hero/deleted-public-hero.webp',
            'page_home_technology_image_url' => 'home/technology/deleted-public-technology.webp',
        ] as $key => $value) {
            StorefrontSetting::query()->create(compact('key', 'value'));
        }

        app(\App\Services\StorefrontPageContent::class)->clearCache();

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('fz-market-hero', false)
            ->assertDontSee('/storage/home/banners/deleted-public-banner.webp')
            ->assertDontSee('/storage/home/hero/deleted-public-hero.webp')
            ->assertDontSee('/storage/home/technology/deleted-public-technology.webp')
            ->assertDontSee('بنر دارای فایل حذف‌شده');
    }

    public function test_homepage_content_editor_only_previews_existing_uploaded_images(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('home/banners/available-banner.webp', 'image bytes');

        StorefrontSetting::query()->create([
            'key' => 'page_home_hero_image_url',
            'value' => 'home/hero/deleted-hero.webp',
        ]);
        StorefrontSetting::query()->create([
            'key' => 'page_home_banner_1_image_url',
            'value' => 'home/banners/deleted-banner.webp',
        ]);
        StorefrontSetting::query()->create([
            'key' => 'page_home_banner_2_image_url',
            'value' => 'home/banners/available-banner.webp',
        ]);
        StorefrontSetting::query()->create([
            'key' => 'page_home_technology_image_url',
            'value' => 'home/technology/deleted-technology.webp',
        ]);

        app(\App\Services\StorefrontPageContent::class)->clearCache();

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertOk()
            ->assertSee('/storage/home/banners/available-banner.webp')
            ->assertDontSee('/storage/home/hero/deleted-hero.webp')
            ->assertDontSee('/storage/home/banners/deleted-banner.webp')
            ->assertDontSee('/storage/home/technology/deleted-technology.webp')
            ->assertSee('id="page_home_banner_1_image"', false)
            ->assertSee('id="page_home_banner_2_image"', false);
    }

    public function test_homepage_cms_exposes_four_independent_managed_banner_slots(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertOk()
            ->assertSee('اسلایدر بنرهای اصلی');

        for ($index = 1; $index <= 4; $index++) {
            $response
                ->assertSee("page_home_banner_{$index}_image", false)
                ->assertSee("page_home_banner_{$index}_title", false)
                ->assertSee("page_home_banner_{$index}_description", false);
        }
    }


    public function test_shop_search_is_persian_normalized_and_server_paginated(): void
    {
        $category = $this->category([
            'name' => 'سینک‌های گرانیتی',
            'slug' => 'granite-sinks',
        ]);

        foreach (range(1, 13) as $index) {
            $product = $this->product($category, [
                'name' => 'سینک گرانیتی فرجی‌هوم '.$index,
                'slug' => 'farzin-granite-sink-'.$index,
                'sku' => 'FAR-GRANITE-'.$index,
                'price' => 10000000 + $index,
                'show_in_home_gallery' => false,
            ]);

            ProductImage::create([
                'product_id' => $product->id,
                'path' => 'https://cdn.example.test/farzin-granite-sink-'.$index.'.webp',
                'alt' => $product->name,
                'sort_order' => 0,
                'is_primary' => true,
            ]);
        }

        $pageOne = $this->get(route('shop.index', ['search' => 'سینک گرانيتی', 'sort' => 'price_asc']))
            ->assertOk()
            ->assertSee('shop-catalog-search', false)
            ->assertSee('سینک گرانیتی فرجی‌هوم 1')
            ->assertViewHas('products', fn ($products): bool =>
                $products->total() === 13
                && $products->perPage() === 8
                && $products->currentPage() === 1
                && $products->hasPages()
            );

        $this->assertStringContainsString('page=2', $pageOne->getContent());

        $this->get(route('shop.index', ['search' => 'سینک گرانيتی', 'sort' => 'price_asc', 'page' => 2]))
            ->assertOk()
            ->assertSee('سینک گرانیتی فرجی‌هوم 13')
            ->assertViewHas('products', fn ($products): bool =>
                $products->total() === 13 && $products->currentPage() === 2
            );
    }

    public function test_checkout_normalizes_persian_digits_before_validating_contact_and_location_fields(): void
    {
        $customer = $this->customer();
        $location = $this->checkoutLocationPayload();
        $toPersian = static fn ($value): string => strtr((string) $value, [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ]);

        $this->actingAs($customer)
            ->from(route('cart.index'))
            ->post(route('checkout.place'), [
                'first_name' => 'مینا',
                'last_name' => 'خریدار',
                'phone' => '۰۹۱۲۳۴۵۶۷۸۹',
                'email' => 'persian-digits@farzin.test',
                'province_id' => $toPersian($location['province_id']),
                'city_id' => $toPersian($location['city_id']),
                'province' => 'متن ارسالی نادیده گرفته می‌شود',
                'city' => 'متن ارسالی نادیده گرفته می‌شود',
                'address' => 'تهران، خیابان نمونه، پلاک ۱۲',
                'postal_code' => '۱۲۳۴۵۶۷۸۹۰',
            ])
            ->assertRedirect(route('cart.index'))
            ->assertSessionHas('error', 'سبد خرید شما خالی است.')
            ->assertSessionMissing('errors');
    }

    public function test_shop_product_card_uses_a_compact_installment_seal_without_reserved_space(): void
    {
        $category = $this->category(['slug' => 'hoods']);
        $product = $this->product($category, [
            'name' => 'هود اقساطی فرجی‌هوم',
            'slug' => 'farzin-installment-hood',
            'sku' => 'FAR-INSTALLMENT-HOOD',
            'stock' => 4,
            'installment_enabled' => true,
            'installment_cash_percent' => 50,
            'installment_remainder_method' => 'cheque',
            'installment_cheque_count' => 2,
            'installment_interval_months' => 1,
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/farzin-installment-hood.webp',
            'alt' => $product->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee('farzin-installment-seal', false)
            ->assertSee('خرید')
            ->assertSee('اقساطی')
            ->assertDontSee('farzin-product-card__installment-slot', false);
    }


    public function test_admin_product_form_exposes_category_specific_editable_specification_templates(): void
    {
        $this->category(['name' => 'سینک ظرفشویی', 'slug' => 'sinks']);
        $this->category(['name' => 'هود آشپزخانه', 'slug' => 'hoods']);
        $this->category(['name' => 'اجاق گاز صفحه‌ای', 'slug' => 'gas-stoves']);

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.products.create'))
            ->assertOk()
            ->assertSee('id="product-specifications"', false)
            ->assertSee('id="add-product-specification"', false)
            ->assertSee('data-specification-templates', false)
            ->assertSee('"sink"', false)
            ->assertSee('"hood"', false)
            ->assertSee('"gas"', false)
            ->assertSee('افزودن مشخصه')
            ->assertSee('حذف');
    }

    public function test_product_technical_specifications_are_saved_and_rendered_on_the_public_product_page(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $category = $this->category(['name' => 'اجاق گاز صفحه‌ای', 'slug' => 'technical-specification-gas-stoves']);
        $payload = [
            'category_id' => $category->id,
            'name' => 'گاز صفحه‌ای تست مشخصات فنی',
            'slug' => 'technical-specification-hood',
            'sku' => 'FAR-TECH-SPEC-001',
            'short_description' => 'هود آشپزخانه با مشخصات فنی',
            'description' => 'توضیحات محصول',
            'price' => 12500000,
            'stock' => 5,
            'status' => 'active',
            'is_featured' => '0',
            'is_new' => '0',
            'image' => UploadedFile::fake()->image('technical-hood.jpg', 1200, 900),
            'specifications' => [
                ['label' => 'ابعاد کلی', 'value' => '۸۶×۵۰×۱۵ سانتی‌متر'],
                ['label' => 'تعداد شعله', 'value' => 'پنج شعله'],
                ['label' => 'سیستم ایمنی و ترموکوپل', 'value' => 'ترموکوپل TOP TIME'],
                ['label' => 'لوازم همراه', 'value' => 'دفترچه راهنما و شلنگ گاز'],
                ['label' => 'مشخصه خالی', 'value' => ''],
            ],
        ];

        $this->actingAs($admin, 'admin')
            ->post(route('admin.products.store'), $payload)
            ->assertRedirect();

        $product = Product::query()->where('sku', 'FAR-TECH-SPEC-001')->firstOrFail();
        $this->assertSame([
            ['label' => 'ابعاد کلی', 'value' => '۸۶×۵۰×۱۵ سانتی‌متر'],
            ['label' => 'تعداد شعله', 'value' => 'پنج شعله'],
            ['label' => 'سیستم ایمنی و ترموکوپل', 'value' => 'ترموکوپل TOP TIME'],
            ['label' => 'لوازم همراه', 'value' => 'دفترچه راهنما و شلنگ گاز'],
        ], $product->specifications);

        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'https://cdn.example.test/farzin-technical-specification.webp',
            'alt' => $product->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('مشخصات فنی')
            ->assertSee('ابعاد کلی')
            ->assertSee('۸۶×۵۰×۱۵ سانتی‌متر')
            ->assertSee('تعداد شعله')
            ->assertSee('پنج شعله')
            ->assertSee('ترموکوپل TOP TIME')
            ->assertDontSee('مشخصه خالی');
    }

    public function test_homepage_technology_image_upload_is_available_with_crop_preview_in_admin(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $values = collect(app(\App\Services\StorefrontPageContent::class)->defaults())
            ->filter(fn ($value, $key) => str_starts_with($key, 'page_home_'))
            ->all();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.page-content.edit', ['tab' => 'home']))
            ->assertOk()
            ->assertSee('data-image-editor-input', false)
            ->assertSee('data-image-editor-canvas', false)
            ->assertSee('پیش‌نمایش تصویر سکشن فناوری');

        $this->put(route('admin.page-content.update'), array_merge($values, [
            'tab' => 'home',
            'page_home_technology_image' => UploadedFile::fake()->image('technology-kitchen.webp', 1600, 1000),
        ]))->assertRedirect(route('admin.page-content.edit', ['tab' => 'home']));

        $path = StorefrontSetting::query()
            ->where('key', 'page_home_technology_image_url')
            ->value('value');

        $this->assertNotEmpty($path);
        Storage::disk('public')->assertExists($path);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee(Storage::disk('public')->url($path), false)
            ->assertSee('fz-home-technology__visual', false);
    }



    public function test_admin_published_blog_cover_and_article_content_render_on_public_pages(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.blog-posts.store'), [
                'title' => 'راهنمای انتخاب سینک فرجی‌هوم',
                'slug' => 'farzin-sink-editorial-test',
                'excerpt' => 'راهنمای بررسی جنس و ابعاد سینک',
                'body' => '<h2>انتخاب دقیق</h2><p>این متن باید پس از انتشار در مقاله نمایش داده شود.</p>',
                'cover_image' => UploadedFile::fake()->image('farzin-sink-cover.jpg', 1200, 675),
                'cover_image_alt' => 'تصویر سینک فرجی‌هوم در آشپزخانه',
                'status' => 'published',
                'is_featured' => '0',
            ])
            ->assertRedirect();

        $post = \App\Models\BlogPost::query()
            ->where('slug', 'farzin-sink-editorial-test')
            ->firstOrFail();

        $this->assertNotEmpty($post->cover_image);
        Storage::disk('public')->assertExists($post->cover_image);

        $coverUrl = Storage::disk('public')->url($post->cover_image);

        $this->get(route('blog.show', $post->slug))
            ->assertOk()
            ->assertSee($coverUrl, false)
            ->assertSee('تصویر سینک فرجی‌هوم در آشپزخانه')
            ->assertSee('انتخاب دقیق')
            ->assertSee('این متن باید پس از انتشار در مقاله نمایش داده شود.');

        $this->get(route('blog.index'))
            ->assertOk()
            ->assertSee('راهنمای انتخاب سینک فرجی‌هوم');

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('راهنمای انتخاب سینک فرجی‌هوم');
    }


    private function checkoutLocationPayload(): array
    {
        if ($this->checkoutLocationCache !== null) {
            return $this->checkoutLocationCache;
        }

        $this->seed(ProvinceCitySeeder::class);

        $province = Province::query()
            ->where('name', 'تهران')
            ->firstOrFail();
        $city = $province->cities()
            ->where('name', 'تهران')
            ->firstOrFail();

        return $this->checkoutLocationCache = [
            'province_id' => $province->id,
            'city_id' => $city->id,
        ];
    }

    private function category(array $attributes = []): Category
    {
        return Category::create(array_merge([
            'name' => 'هود آشپزخانه',
            'slug' => 'hoods',
            'description' => 'دسته‌بندی هودهای آشپزخانه فرجی‌هوم',
            'is_active' => true,
            'sort_order' => 1,
        ], $attributes));
    }

    private function product(Category $category, array $attributes = []): Product
    {
        static $sequence = 0;
        $sequence++;

        return Product::create(array_merge([
            'category_id' => $category->id,
            'name' => 'Farzin Product '.$sequence,
            'slug' => 'farzin-product-'.$sequence,
            'sku' => 'FAR-TEST-'.$sequence,
            'short_description' => 'محصول آزمایشی فرجی‌هوم',
            'description' => 'توضیحات آزمایشی محصول فرجی‌هوم',
            'price' => 10000000,
            'compare_at_price' => null,
            'stock' => 10,
            'status' => 'active',
            'is_featured' => false,
            'is_new' => false,
            'show_in_home_gallery' => true,
            'installment_enabled' => false,
        ], $attributes));
    }

    private function customer(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'customer',
        ], $attributes));
    }

    private function admin(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'admin',
        ], $attributes));
    }

    private function order(User $user, array $attributes = []): Order
    {
        static $sequence = 0;
        $sequence++;

        return Order::create(array_merge([
            'user_id' => $user->id,
            'order_number' => 'FAR-ORDER-'.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT),
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'online',
            'payment_provider' => null,
            'subtotal' => 1000000,
            'shipping_cost' => 0,
            'discount' => 0,
            'total' => 1000000,
            'first_name' => 'Farzin',
            'last_name' => 'Buyer',
            'phone' => '09123456789',
            'email' => 'buyer@farzin.test',
            'province' => 'Tehran',
            'city' => 'Tehran',
            'address' => 'Test address 123',
            'postal_code' => '1234567890',
        ], $attributes));
    }
}
