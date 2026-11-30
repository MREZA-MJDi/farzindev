<?php

use App\Http\Controllers\Admin\SmtpSettingsController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\ContactMessageController;
use App\Http\Controllers\Admin\CmsController as AdminCmsController;
use App\Http\Controllers\Admin\MediaController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ChequeReviewController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\PublicSeoRedirectController;
use App\Http\Controllers\Admin\BlogTermController as AdminBlogTermController;
use App\Http\Controllers\Admin\BlogAppearanceController as AdminBlogAppearanceController;
use App\Http\Controllers\Admin\SeoRedirectController as AdminSeoRedirectController;
use App\Http\Controllers\Admin\BlogPostController as AdminBlogPostController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PolicyPageController;
use App\Http\Controllers\RobotsController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\WishlistController;
use App\Http\Middleware\VerifyTurnstile;
use App\Http\Controllers\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\PageContentController as AdminPageContentController;
use App\Http\Controllers\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Admin\ProductAttributeController as AdminProductAttributeController;
use App\Http\Controllers\Admin\CategoryAttributeController as AdminCategoryAttributeController;
use App\Http\Controllers\Admin\ProductImageController as AdminProductImageController;
use App\Http\Controllers\Admin\ProductVariantController as AdminProductVariantController;
use App\Http\Controllers\Admin\StorefrontSettingController as AdminStorefrontSettingController;
use App\Http\Controllers\Admin\SeoSettingsController as AdminSeoSettingsController;
use Illuminate\Support\Facades\Route;


/*
|--------------------------------------------------------------------------
| Public
|--------------------------------------------------------------------------
*/

Route::get('/', [HomeController::class, 'index'])
    ->name('home');

// Public, read-only address data used by the accessible checkout picker.
Route::get('/api/provinces', [LocationController::class, 'provinces'])
    ->name('api.provinces.index');

Route::get('/api/provinces/{province}/cities', [LocationController::class, 'cities'])
    ->whereNumber('province')
    ->name('api.provinces.cities');

Route::get('/robots.txt', RobotsController::class)
    ->name('robots');

Route::get('/sitemap.xml', SitemapController::class)
    ->name('sitemap');

Route::get('/sitemap/{type}/{page}.xml', [SitemapController::class, 'segment'])
    ->whereIn('type', ['pages', 'categories', 'products', 'blog', 'blog-categories', 'blog-tags'])
    ->whereNumber('page')
    ->name('sitemap.segment');

Route::get('/shop', [ShopController::class, 'index'])
    ->name('shop.index');

Route::get('/blog', [BlogController::class, 'index'])
    ->name('blog.index');

Route::get('/blog/feed.xml', [BlogController::class, 'feed'])
    ->name('blog.feed');

Route::get('/blog/category/{slug}', [BlogController::class, 'category'])
    ->name('blog.category');

Route::get('/blog/tag/{slug}', [BlogController::class, 'tag'])
    ->name('blog.tag');

Route::get('/blog/{slug}', [BlogController::class, 'show'])
    ->name('blog.show');


Route::get('/product/{slug}', [ProductController::class, 'show'])
    ->name('product.show');

Route::get('/categories', [CategoryController::class, 'index'])
    ->name('categories.index');

Route::get(
    '/categories/{slug}',
    [CategoryController::class, 'show']
)->name('categories.show');

Route::view('/about', 'about.index')
    ->name('about');

Route::view('/terms', 'legal.terms')
    ->name('terms');

Route::view('/privacy', 'legal.privacy')
    ->name('privacy');

Route::get('/shipping-returns', [PolicyPageController::class, 'shipping'])->name('shipping-returns');
Route::get('/warranty', [PolicyPageController::class, 'warranty'])->name('warranty');
Route::get('/payment-installments', [PolicyPageController::class, 'installments'])->name('payment-installments');
Route::get('/faq', [PolicyPageController::class, 'faq'])->name('faq');


/*
|--------------------------------------------------------------------------
| Contact
|--------------------------------------------------------------------------
|
| Contact page and contact form are public.
| Guests are allowed to send messages.
|
*/

Route::get(
    '/contact',
    [ContactController::class, 'index']
)->name('contact');

Route::post(
    '/contact',
    [ContactController::class, 'store']
)->middleware(['throttle:5,1', VerifyTurnstile::class])
    ->name('contact.store');


/*
|--------------------------------------------------------------------------
| Cart
|--------------------------------------------------------------------------
*/

Route::prefix('cart')
    ->name('cart.')
    ->group(function () {

        Route::get(
            '/',
            [CartController::class, 'index']
        )->name('index');

        Route::post(
            '/{product}/add',
            [CartController::class, 'add']
        )->name('add');

        // Guests can manage only items in the cart bound to their session.
        // Ownership is enforced in CartController for both guests and customers.
        Route::patch(
            '/item/{item}',
            [CartController::class, 'update']
        )->name('update');

        Route::delete(
            '/item/{item}',
            [CartController::class, 'remove']
        )->name('remove');

        Route::delete(
            '/',
            [CartController::class, 'clear']
        )->name('clear');
    });


/*
|--------------------------------------------------------------------------
| Guest Authentication
|--------------------------------------------------------------------------
*/

Route::middleware('guest:web')->group(function () {

    Route::get(
        '/login',
        [AuthController::class, 'showLogin']
    )->name('login');

    Route::post(
        '/login',
        [AuthController::class, 'login']
    )->middleware(['throttle:5,1', VerifyTurnstile::class])
        ->name('login.store');

    Route::get(
        '/register',
        [AuthController::class, 'showRegister']
    )->name('register');

    Route::post(
        '/register',
        [AuthController::class, 'register']
    )->middleware(['throttle:10,1', VerifyTurnstile::class])
        ->name('register.store');
});


/*
|--------------------------------------------------------------------------
| Logout
|--------------------------------------------------------------------------
*/

Route::post(
    '/logout',
    [AuthController::class, 'logout']
)
    ->middleware('auth:web')
    ->name('logout');


/*
|--------------------------------------------------------------------------
| Payment Callback
|--------------------------------------------------------------------------
|
| IMPORTANT:
| External gateway callbacks MUST NOT require customer authentication.
|
*/

Route::match(
    ['GET', 'POST'],
    '/checkout/payment/callback/{gateway}',
    [CheckoutController::class, 'paymentCallback']
)->name('checkout.payment.callback');

/*
|--------------------------------------------------------------------------
| Checkout preview
|--------------------------------------------------------------------------
|
| Guests may view only the cart bound to their own browser session. Order
| creation and payment routes remain behind the customer authorization group.
|
*/
Route::get(
    '/checkout',
    [CheckoutController::class, 'index']
)->name('checkout.index');


/*
|--------------------------------------------------------------------------
| Customer Area
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:web', 'customer'])->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Checkout
    |--------------------------------------------------------------------------
    */

    Route::prefix('checkout')
        ->name('checkout.')
        ->group(function () {

            Route::post(
                '/',
                [CheckoutController::class, 'placeOrder']
            )->middleware(['throttle:5,1', VerifyTurnstile::class])->name('place');

            Route::get(
                '/payment/{order}',
                [CheckoutController::class, 'payment']
            )->name('payment');

            Route::get(
                '/payment/{order}/provider/{gateway}',
                [CheckoutController::class, 'providerStatus']
            )->name('provider-status');

            Route::post(
                '/payment/{order}/installment',
                [CheckoutController::class, 'startInstallmentPayment']
            )->name('payment.installment');

            Route::get(
                '/installment/{order}',
                [CheckoutController::class, 'installment']
            )->name('installment');

            Route::post('/installment/{order}/cheques', [ChequeReviewController::class, 'submit'])
                ->middleware('throttle:5,1')->name('cheques.submit');

            Route::post(
                '/payment/{order}/livora-installment',
                [CheckoutController::class, 'startInternalInstallment']
            )->name('payment.livora-installment');
        });



    /*
    |--------------------------------------------------------------------------
    | Account
    |--------------------------------------------------------------------------
    */

    Route::prefix('account')
        ->name('account.')
        ->group(function () {

            Route::get(
                '/',
                [AccountController::class, 'index']
            )->name('index');


            /*
            | Profile
            */

            Route::get(
                '/profile',
                [AccountController::class, 'editProfile']
            )->name('profile.edit');

            Route::put(
                '/profile',
                [AccountController::class, 'updateProfile']
            )->name('profile.update');


            /*
            | Addresses
            */

            Route::get(
                '/addresses',
                [AccountController::class, 'addresses']
            )->name('addresses.index');

            Route::post(
                '/addresses',
                [AccountController::class, 'storeAddress']
            )->name('addresses.store');

            Route::put(
                '/addresses/{address}',
                [AccountController::class, 'updateAddress']
            )->name('addresses.update');

            Route::delete(
                '/addresses/{address}',
                [AccountController::class, 'deleteAddress']
            )->name('addresses.destroy');

            Route::patch(
                '/addresses/{address}/default',
                [AccountController::class, 'setDefaultAddress']
            )->name('addresses.default');


            /*
            | Orders
            */

            Route::get(
                '/orders',
                [OrderController::class, 'index']
            )->name('orders.index');

            Route::get(
                '/orders/{order}',
                [OrderController::class, 'show']
            )->name('orders.show');


            /*
            | Wishlist
            */

            Route::get(
                '/wishlist',
                [WishlistController::class, 'index']
            )->name('wishlist.index');

            Route::post(
                '/wishlist/{product}',
                [WishlistController::class, 'store']
            )->name('wishlist.store');

            Route::delete(
                '/wishlist/{product}',
                [WishlistController::class, 'destroy']
            )->name('wishlist.destroy');
        });

});


/*
|--------------------------------------------------------------------------
| Admin
|--------------------------------------------------------------------------
*/

Route::prefix(config('farzin.admin_path', 'admin'))
    ->name('admin.')
    ->group(function () {
        Route::get('login', [AdminAuthController::class, 'create'])
            ->middleware('guest:admin')
            ->name('login');

        Route::post('login', [AdminAuthController::class, 'store'])
            ->middleware(['guest:admin', 'throttle:10,1'])
            ->name('login.store');

        Route::post('logout', [AdminAuthController::class, 'destroy'])
            ->middleware('auth:admin')
            ->name('logout');

        Route::middleware(['auth:admin', 'admin'])->group(function () {

        Route::get('smtp-settings', [SmtpSettingsController::class, 'edit'])->name('smtp-settings.edit');
        Route::put('smtp-settings', [SmtpSettingsController::class, 'update'])->name('smtp-settings.update');
        Route::post('smtp-settings/test', [SmtpSettingsController::class, 'test'])->middleware('throttle:5,1')->name('smtp-settings.test');
        Route::post('smtp-settings/inbox/sync', [SmtpSettingsController::class, 'syncInbox'])->middleware('throttle:5,1')->name('smtp-settings.inbox.sync');
        Route::post('smtp-settings/mailbox', [SmtpSettingsController::class, 'createMailbox'])->middleware('throttle:5,1')->name('smtp-settings.mailbox.create');
        Route::post('smtp-settings/infor', [SmtpSettingsController::class, 'uploadVerificationFile'])->middleware('throttle:5,1')->name('smtp-settings.infor.upload');
        Route::get('smtp-settings/inbox/status', [SmtpSettingsController::class, 'inboxStatus'])->name('smtp-settings.inbox.status');

        Route::get('cms', [AdminCmsController::class, 'index'])->name('cms.index');

        Route::get(
            'storefront-settings',
            [AdminStorefrontSettingController::class, 'edit']
        )->name('storefront-settings.edit');

        Route::put(
            'storefront-settings',
            [AdminStorefrontSettingController::class, 'update']
        )->name('storefront-settings.update');

        Route::get(
            'seo-settings',
            [AdminSeoSettingsController::class, 'edit']
        )->name('seo-settings.edit');

        Route::put(
            'seo-settings',
            [AdminSeoSettingsController::class, 'update']
        )->name('seo-settings.update');

        Route::get('page-content', [AdminPageContentController::class, 'edit'])->name('page-content.edit');
        Route::put('page-content', [AdminPageContentController::class, 'update'])->name('page-content.update');

        Route::get('blog-appearance', [AdminBlogAppearanceController::class, 'edit'])->name('blog-appearance.edit');
        Route::put('blog-appearance', [AdminBlogAppearanceController::class, 'update'])->name('blog-appearance.update');

        Route::resource(
            'blog-posts',
            AdminBlogPostController::class
        )->except(['show']);

        Route::resource(
            'blog-terms',
            AdminBlogTermController::class
        )->except(['show']);

        Route::get('seo-redirects', [AdminSeoRedirectController::class, 'index'])
            ->name('seo-redirects.index');
        Route::post('seo-redirects', [AdminSeoRedirectController::class, 'store'])
            ->name('seo-redirects.store');
        Route::put('seo-redirects/{seoRedirect}', [AdminSeoRedirectController::class, 'update'])
            ->name('seo-redirects.update');
        Route::delete('seo-redirects/{seoRedirect}', [AdminSeoRedirectController::class, 'destroy'])
            ->name('seo-redirects.destroy');

        Route::get('session/heartbeat', fn () => response()
            ->json(['ok' => true])
            ->header('Cache-Control', 'private, no-store')
        )->name('session.heartbeat');

        /*
        |--------------------------------------------------------------------------
        | Dashboard
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/',
            [AdminDashboardController::class, 'index']
        )->name('dashboard');


        /*
        |--------------------------------------------------------------------------
        | Categories
        |--------------------------------------------------------------------------
        */

        Route::resource(
            'categories',
            AdminCategoryController::class
        );

        Route::get('categories/{category}/attributes', [AdminCategoryAttributeController::class, 'edit'])
            ->name('categories.attributes.edit');
        Route::put('categories/{category}/attributes', [AdminCategoryAttributeController::class, 'update'])
            ->name('categories.attributes.update');

        Route::resource('product-attributes', AdminProductAttributeController::class)->except(['show']);


        /*
        |--------------------------------------------------------------------------
        | Products
        |--------------------------------------------------------------------------
        */

        Route::resource(
            'products',
            AdminProductController::class
        );

        Route::post(
            'products/{product}/images',
            [AdminProductImageController::class, 'storeForProduct']
        )->name('products.images.store');


        /*
        |--------------------------------------------------------------------------
        | Product Images
        |--------------------------------------------------------------------------
        */

        Route::resource(
            'product-images',
            AdminProductImageController::class
        );


        /*
        |--------------------------------------------------------------------------
        | Product Variants
        |--------------------------------------------------------------------------
        */

        Route::resource(
            'product-variants',
            AdminProductVariantController::class
        );


        /*
        |--------------------------------------------------------------------------
        | Orders
        |--------------------------------------------------------------------------
        */

        Route::get(
            'orders',
            [AdminOrderController::class, 'index']
        )->name('orders.index');

        Route::get(
            'orders/{order}',
            [AdminOrderController::class, 'show']
        )->name('orders.show');

        Route::patch(
            'orders/{order}/status',
            [AdminOrderController::class, 'updateStatus']
        )->name('orders.status');

        Route::patch('orders/{order}/cheques', [ChequeReviewController::class, 'decide'])
            ->name('orders.cheques.decide');

        Route::get('orders/{order}/cheques/{installment}', [ChequeReviewController::class, 'download'])
            ->name('orders.cheques.download');


        /*
        |--------------------------------------------------------------------------
        | Customers
        |--------------------------------------------------------------------------
        */

        Route::get(
            'customers',
            [AdminCustomerController::class, 'index']
        )->name('customers.index');

        Route::get(
            'customers/{customer}',
            [AdminCustomerController::class, 'show']
        )->name('customers.show');

        Route::get(
            'customers/{customer}/edit',
            [AdminCustomerController::class, 'edit']
        )->name('customers.edit');

        Route::put(
            'customers/{customer}',
            [AdminCustomerController::class, 'update']
        )->name('customers.update');


        /*
        |--------------------------------------------------------------------------
        | Media
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/media',
            [MediaController::class, 'index']
        )->name('media.index');

        Route::get(
            '/media/create',
            [MediaController::class, 'create']
        )->name('media.create');

        Route::post(
            '/media',
            [MediaController::class, 'store']
        )->name('media.store');

        Route::delete(
            '/media/{media}',
            [MediaController::class, 'destroy']
        )->name('media.destroy');


        /*
        |--------------------------------------------------------------------------
        | Contact Messages
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/contact-messages',
            [ContactMessageController::class, 'index']
        )->name('contact-messages.index');

        Route::get(
            '/contact-messages/{contactMessage}',
            [ContactMessageController::class, 'show']
        )->name('contact-messages.show');

        Route::patch(
            '/contact-messages/{contactMessage}/read',
            [ContactMessageController::class, 'markAsRead']
        )->name('contact-messages.read');

        Route::delete(
            '/contact-messages/{contactMessage}',
            [ContactMessageController::class, 'destroy']
        )->name('contact-messages.destroy');
        });
    });


// CMS-managed redirects are the last public route, after all known pages.
Route::fallback([PublicSeoRedirectController::class, 'handle'])
    ->name('fallback');
