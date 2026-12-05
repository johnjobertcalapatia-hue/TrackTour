<?php

use App\Http\Controllers\Admin\AdminAuditLogController;
use App\Http\Controllers\Admin\AdminBusinessCategoryController;
use App\Http\Controllers\Admin\AdminBusinessController;
use App\Http\Controllers\Admin\AdminPayoutController;
use App\Http\Controllers\Admin\AdminPurchasingCashController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminLiveController;
use App\Http\Controllers\Admin\AdminMapController;
use App\Http\Controllers\Admin\AdminMunicipalityController;
use App\Http\Controllers\Admin\AdminNotificationController;
use App\Http\Controllers\Admin\AdminOfficeProfileController;
use App\Http\Controllers\Admin\AdminPosSalesController;
use App\Http\Controllers\Admin\AdminReportController;
use App\Http\Controllers\Admin\AdminRiderController;
use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\AdminSystemController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DocumentOcrController;
use App\Http\Controllers\Api\FormDraftController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\StaffDashboardApiController;
use App\Http\Controllers\Api\SocketTokenController;
use App\Http\Controllers\Api\TripTrackingController;
use App\Http\Controllers\Api\VerificationDocumentController;
use App\Http\Controllers\Auth\RegistrationCodeController;
use App\Http\Controllers\BusinessOwnerBookingController;
use App\Http\Controllers\BusinessRegistrationController;
use App\Http\Controllers\BusinessOwnerBookingManageController;
use App\Http\Controllers\BusinessOwnerBusinessController;
use App\Http\Controllers\BusinessOwnerBusinessManageController;
use App\Http\Controllers\BusinessOwnerDashboardController;
use App\Http\Controllers\BusinessOwnerFoodController;
use App\Http\Controllers\BusinessOwnerMenuController;
use App\Http\Controllers\BusinessOwnerMenuManageController;
use App\Http\Controllers\BusinessOwnerNotificationController;
use App\Http\Controllers\BusinessOwnerOfferingController;
use App\Http\Controllers\BusinessOwner\BusinessOwnerArchiveController;
use App\Http\Controllers\BusinessOwner\BusinessOwnerKitchenController;
use App\Http\Controllers\BusinessOwner\BusinessOwnerExportController;
use App\Http\Controllers\BusinessOwner\BusinessOwnerExpenseController;
use App\Http\Controllers\BusinessOwnerOfferingCategoryController;
use App\Http\Controllers\BusinessOwnerOrderController;
use App\Http\Controllers\BusinessOwnerPaymentController;
use App\Http\Controllers\BusinessOwnerPreparationController;
use App\Http\Controllers\BusinessOwnerProfileController;
use App\Http\Controllers\BusinessOwnerPromotionController;
use App\Http\Controllers\BusinessOwnerPromotionManageController;
use App\Http\Controllers\BusinessOwnerReportController;
use App\Http\Controllers\BusinessOwnerSalesController;
use App\Http\Controllers\BusinessOwnerStaffController;
use App\Http\Controllers\Rider\RiderController;
use App\Http\Controllers\Rider\RiderDeliveryController;
use App\Http\Controllers\Rider\RiderDiagnosticsController;
use App\Http\Controllers\Rider\RiderDispatchController;
use App\Http\Controllers\Rider\RiderPayoutController;
use App\Http\Controllers\Rider\RiderMapController;
use App\Http\Controllers\Rider\RiderProfileController;
use App\Http\Controllers\Rider\RiderPurchasingController;
use App\Http\Controllers\Rider\RiderPickupStopController;
use App\Http\Controllers\StaffMenuController;
use App\Http\Controllers\TourismOffice\BusinessOwnerApprovalController;
use App\Http\Controllers\TourismOffice\LandingContentController;
use App\Http\Controllers\TourismOffice\TourismOfficeController;
use App\Http\Controllers\TourismOffice\TourismManagementController;
use App\Http\Controllers\TourismOffice\TourismOfficeDocumentController;
use App\Http\Controllers\TourismOffice\TourismOfficeFullController;
use App\Http\Controllers\Tourist\BookingController;
use App\Http\Controllers\Tourist\StaysController;
use App\Http\Controllers\Tourist\EventController;
use App\Http\Controllers\Tourist\EventShowController;
use App\Http\Controllers\Tourist\ExploreController;
use App\Http\Controllers\Tourist\FavoriteController;
use App\Http\Controllers\Tourist\FoodController;
use App\Http\Controllers\Tourist\GroupOrderController;
use App\Http\Controllers\Tourist\HistoryController;
use App\Http\Controllers\Tourist\MessageController;
use App\Http\Controllers\Tourist\NotificationController;
use App\Http\Controllers\Tourist\ReviewController;
use App\Http\Controllers\Tourist\TouristProfileController;
use App\Http\Controllers\Tourist\TransportController;
use App\Http\Controllers\Tourist\TransportLocationController;
use App\Http\Controllers\Tourist\TouristController;
use App\Http\Controllers\Tourist\TouristDestinationController;
use App\Models\Municipality;
use Illuminate\Support\Facades\Route;

// ─── Public Auth Routes ──────────────────────────────────────────────
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1,auth-register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1,auth-login');
Route::post('/email/verification-link', [AuthController::class, 'resendTouristVerificationLink'])
    ->middleware('throttle:5,1');
Route::get('/email/verification-link/{id}/{hash}', [AuthController::class, 'verifyTouristEmail'])
    ->whereNumber('id')
    ->middleware('throttle:6,1')
    ->name('api.tourist-email-verification.verify');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:3,5');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
// Every self-registration (tourist, business owner, rider) first proves the
// email with this code; /register creates nothing without it.
// Each sign-up step has its own throttle key (3rd argument): without one, every
// plain throttle shares one per-IP counter, so typing the email (check-email) and
// sending/verifying the email code used up the SMS route's 3/minute (2026-11-30).
Route::post('/auth/registration-code', [RegistrationCodeController::class, 'send'])->middleware('throttle:5,1,registration-code');
Route::post('/auth/registration-code/verify', [RegistrationCodeController::class, 'verify'])->middleware('throttle:10,1,registration-code-verify');
// Stage 9: then the mobile number, by SMS (only after the email code checks out).
Route::post('/auth/registration-mobile-code', [\App\Http\Controllers\Auth\RegistrationMobileCodeController::class, 'send'])->middleware('throttle:3,1,registration-mobile-code');
Route::post('/auth/registration-mobile-code/verify', [\App\Http\Controllers\Auth\RegistrationMobileCodeController::class, 'verify'])->middleware('throttle:10,1,registration-mobile-code-verify');
Route::post('/auth/check-email', [AuthController::class, 'checkEmail'])->middleware('throttle:30,1,auth-check-email');
Route::post('/auth/check-mobile', [AuthController::class, 'checkMobile'])->middleware('throttle:30,1,auth-check-mobile');
// Staff activation (Staff Management Stage 1): single-use, 72-hour invitation link.
Route::get('/staff-invitations/{token}', [\App\Http\Controllers\StaffInvitationController::class, 'show'])->middleware('throttle:30,1');
Route::post('/staff-invitations/{token}/accept', [\App\Http\Controllers\StaffInvitationController::class, 'accept'])->middleware('throttle:10,1');

// PayMongo Webhook (public — verified by signature)
Route::post('/payments/webhook', [PaymentController::class, 'webhook']);

// Which payment choices the app may offer (public; online payment can be switched off)
Route::get('/payments/options', [PaymentController::class, 'options']);

// Payment check (public — payment number is a unique secret)
Route::get('/payments/check/{paymentNumber}', [PaymentController::class, 'checkAndConfirm']);
Route::get('/payments/return', [PaymentController::class, 'paymongoReturn']);


// Public: approved businesses for the landing page map
Route::get('/map/businesses', [ExploreController::class, 'landingMap']);

// Public: which covered municipality is the visitor in (nearest centre, ≤ 25 km)
// Public: resort type + facility catalogue (dynamic resort system)
Route::get('/resort-catalogue', [\App\Http\Controllers\ResortProfileController::class, 'catalogue']);

Route::get('/municipalities/locate', \App\Http\Controllers\Api\MunicipalityLocateController::class)
    ->middleware('throttle:30,1');
// Public: Tourism Offices that register riders (walk-in applicants)
Route::get('/rider-registration/offices', \App\Http\Controllers\Api\RiderRegistrationOfficeController::class);

// Public: real photos of a municipality (cover → attractions → businesses) for the tourist UI
Route::get('/municipalities/{municipality}/photos', \App\Http\Controllers\Api\MunicipalityPhotosController::class);

Route::get('/municipalities', function () {
    $municipalities = Municipality::with('barangays:id,municipality_id,name')
        ->withCount(['destinations', 'businesses'])
        ->orderBy('name')
        // province: the sign-up address form's Province dropdown.
        ->get(['id', 'name', 'province', 'logo', 'cover_photo']);

    // Each municipal Tourism Office's logo and cover photo (landing "Where to
    // Next?" cards). Bansud's office is the Bansud Tourism Office, whose logo
    // and cover live in the office profile settings when the municipality has
    // none of its own.
    $bansudOffice = \Illuminate\Support\Facades\DB::table('tourism_settings')
        ->whereNull('municipality_id')->whereIn('key', ['office_logo', 'office_cover'])->pluck('value', 'key');
    $municipalities->each(function (Municipality $m) use ($bansudOffice) {
        $isBansud = strcasecmp($m->name, 'Bansud') === 0;
        $m->setAttribute('logo_url', $m->logo ?: ($isBansud ? ($bansudOffice['office_logo'] ?? null) : null));
        $m->setAttribute('cover_url', $m->cover_photo ?: ($isBansud ? ($bansudOffice['office_cover'] ?? null) : null));
        $m->makeHidden(['logo', 'cover_photo']);
    });

    return response()->json([
        'success' => true,
        'message' => 'Municipalities retrieved successfully.',
        'data' => $municipalities,
    ]);
});

// Public: landing page content (hero video/text, categories, spots)
Route::get('/landing-content', [LandingContentController::class, 'content']);

// Public: landing page card feed (destinations + businesses, live from DB)
Route::get('/landing/cards', [LandingContentController::class, 'cards']);

// ═══════════════════════════════════════════════════════════════════
// Public Tourist Browse (guests can explore without signing in)
// ═══════════════════════════════════════════════════════════════════
Route::prefix('tourist')->group(function () {
    // Explore
    Route::get('/explore', [ExploreController::class, 'index']);
    Route::get('/explore/search', [ExploreController::class, 'searchSuggestions']);
    Route::get('/for-you', [ExploreController::class, 'forYou']);
    Route::get('/explore/categories', [ExploreController::class, 'categories']);
    Route::get('/explore/featured', [ExploreController::class, 'featured']);
    Route::get('/explore/directory', [ExploreController::class, 'directory']);
    Route::get('/explore/map', [ExploreController::class, 'map']);
    Route::get('/explore/municipality/{municipality}', [ExploreController::class, 'municipality']);

    // Destinations
    Route::get('/destinations', [TouristDestinationController::class, 'index']);
    Route::get('/destinations/categories', [TouristDestinationController::class, 'categories']);
    Route::get('/destinations/{destination}', [TouristDestinationController::class, 'show']);

    Route::get('/explore/{business}', [ExploreController::class, 'show']);
    Route::get('/explore/{business}/reviews', [ExploreController::class, 'reviews'])->whereNumber('business')->middleware('throttle:60,1');
    // Resort reservations Stage 6: availability calendar of a resort's published offerings.
    // Each reservation route counts against its own limit (third throttle argument = key
    // prefix): without it, every plain throttle shares one counter per user / IP, so
    // browsing quotes used up the 10 reservations a minute (2026-11-30).
    Route::get('/resorts/{business}/availability', [\App\Http\Controllers\ResortAvailabilityController::class, 'show'])->whereNumber('business')->middleware('throttle:60,1,resort-availability');
    // Resort reservations Stage 7: price a stay (read-only, no login needed).
    Route::post('/resorts/{business}/quote', [\App\Http\Controllers\Tourist\ResortReservationController::class, 'quote'])->whereNumber('business')->middleware('throttle:60,1,resort-quote');

    // Food
    Route::get('/food', [FoodController::class, 'index']);
    Route::get('/food/{offering}', [FoodController::class, 'show']);

    // Business posts feed (Promotions Part B): published posts of approved businesses only.
    Route::get('/posts', [\App\Http\Controllers\Tourist\PostFeedController::class, 'index']);
    Route::get('/posts/{id}', [\App\Http\Controllers\Tourist\PostFeedController::class, 'show'])->whereNumber('id');
    Route::get('/posts/{id}/comments', [\App\Http\Controllers\Tourist\PostFeedController::class, 'comments'])->whereNumber('id');
    // Views and shares are counted server-side, once per viewer per window (PostEngagement).
    Route::middleware('throttle:120,1')->group(function () {
        Route::post('/posts/{id}/view', [\App\Http\Controllers\Tourist\PostFeedController::class, 'view'])->whereNumber('id');
        Route::post('/posts/{id}/share', [\App\Http\Controllers\Tourist\PostFeedController::class, 'share'])->whereNumber('id');
    });

    // Stays listing & Events
    Route::get('/booking', [BookingController::class, 'index']);
    // Stays & Deals browse page (all approved accommodations + attraction/resort promotions)
    Route::get('/stays', [StaysController::class, 'index']);
    Route::get('/events', [EventController::class, 'index']);
    Route::get('/events/{id}', EventShowController::class);
});

// ─── Authenticated Routes ────────────────────────────────────────────
Route::middleware('token.only')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);
    Route::post('/email/verification-notification', [AuthController::class, 'sendVerificationEmail'])
        ->middleware('throttle:5,1');
    Route::post('/email/verification-otp', [AuthController::class, 'verifyEmailOtp'])
        ->middleware('throttle:10,1');
    Route::post('/password/confirm', [AuthController::class, 'confirmPassword']);

    // Realtime socket room token (user:{id}) for the Zero-DB socket engine.
    Route::get('/socket/user-token', [SocketTokenController::class, 'userToken']);
    Route::get('/business-documents/{businessDocument}/file', [VerificationDocumentController::class, 'business'])
        ->name('api.business-documents.file');
    Route::get('/users/{kyc}/verification-documents/{document}', [VerificationDocumentController::class, 'kyc'])
        ->name('api.user-kyc.file');
    Route::get('/rider-details/{riderDetail}/verification-documents/{document}', [VerificationDocumentController::class, 'rider'])
        ->name('api.rider-documents.file');

    // Form Drafts
    Route::get('/drafts', [FormDraftController::class, 'index']);
    Route::get('/drafts/{draftKey}', [FormDraftController::class, 'show']);
    Route::post('/drafts', [FormDraftController::class, 'store']);
    Route::delete('/drafts/{draftKey}', [FormDraftController::class, 'destroy']);

    // System maintenance notices for the signed-in user's role (portal banner)
    Route::get('/system-notices/active', [\App\Http\Controllers\Admin\AdminSystemNoticeController::class, 'active']);

    // Document OCR
    Route::post('/documents/extract', [DocumentOcrController::class, 'extract']);
    Route::get('/documents/ocr-status', [DocumentOcrController::class, 'status']);

    // ═══════════════════════════════════════════════════════════════════
    // Payment API (PayMongo / GCash)
    // ═══════════════════════════════════════════════════════════════════
    Route::prefix('payments')->group(function () {
        Route::post('/create-intent', [PaymentController::class, 'createIntent']);
        Route::get('/callback', [PaymentController::class, 'callback']);
        Route::get('/status/{paymentNumber}', [PaymentController::class, 'status']);
        Route::post('/{paymentNumber}/refund', [PaymentController::class, 'refund']);
    });

    // Trip Tracking API
    Route::prefix('trips')->group(function () {
        Route::post('{trip}/start', [TripTrackingController::class, 'start']);
        Route::post('{trip}/location', [TripTrackingController::class, 'updateLocation']);
        Route::post('{trip}/end', [TripTrackingController::class, 'end']);
        Route::get('{trip}/tracking', [TripTrackingController::class, 'tracking']);
    });

    // ═══════════════════════════════════════════════════════════════════
    // Tourist API
    // ═══════════════════════════════════════════════════════════════════
    Route::middleware('role:tourist')->prefix('tourist')->group(function () {
        Route::get('/dashboard', [TouristController::class, 'dashboard']);

        // Food
        Route::post('/food/order', [FoodController::class, 'orderFlat']);
        Route::post('/food/delivery-fee', [FoodController::class, 'quoteDeliveryFee']);
        Route::post('/food/availability', [FoodController::class, 'checkAvailability']);
        Route::get('/food/order/{order}/status', [FoodController::class, 'orderStatus']);
        Route::post('/food/order/{order}/cancel', [FoodController::class, 'cancelOrder']);
        Route::post('/food/order/{order}/cancel-item', [FoodController::class, 'cancelItem']);
        Route::post('/food/order/{order}/rate', [FoodController::class, 'rateOrder']);
        // Per-dish review (My Orders → To Review → Write review): stars, feedback, photos
        Route::post('/food/order/{order}/items/{item}/review', [\App\Http\Controllers\Tourist\OrderItemReviewController::class, 'store']);
        Route::post('/food/order/{order}/confirm-delivery', [FoodController::class, 'confirmDelivery']);

        // Multi-restaurant group checkout
        Route::post('/food/group-order', [GroupOrderController::class, 'store']);
        // Likes on business posts: one per tourist per post (Promotions Part B).
        Route::middleware('throttle:60,1')->group(function () {
            Route::post('/posts/{id}/like', [\App\Http\Controllers\Tourist\PostFeedController::class, 'like'])->whereNumber('id');
            Route::delete('/posts/{id}/like', [\App\Http\Controllers\Tourist\PostFeedController::class, 'unlike'])->whereNumber('id');
            Route::post('/posts/{id}/save', [\App\Http\Controllers\Tourist\PostFeedController::class, 'save'])->whereNumber('id');
            Route::delete('/posts/{id}/save', [\App\Http\Controllers\Tourist\PostFeedController::class, 'unsave'])->whereNumber('id');
            Route::delete('/posts/{id}/comments/{comment}', [\App\Http\Controllers\Tourist\PostFeedController::class, 'deleteComment'])->whereNumber('id')->whereNumber('comment');
            Route::post('/businesses/{id}/follow', [\App\Http\Controllers\Tourist\PostFeedController::class, 'follow'])->whereNumber('id');
            Route::delete('/businesses/{id}/follow', [\App\Http\Controllers\Tourist\PostFeedController::class, 'unfollow'])->whereNumber('id');
        });
        Route::post('/posts/{id}/comments', [\App\Http\Controllers\Tourist\PostFeedController::class, 'comment'])->whereNumber('id')->middleware('throttle:10,1');
        Route::get('/food/group-order/{id}', [GroupOrderController::class, 'show']);

        // Bookings (index is public; show requires auth — business detail)
        Route::get('/booking/{id}/detail', [BookingController::class, 'detail']);
        Route::get('/booking/{business}', [BookingController::class, 'show']);
        Route::post('/booking/{business}', [BookingController::class, 'store']);
        Route::post('/booking/{id}/cancel', [BookingController::class, 'cancel']);
        // Resort reservations Stage 7: reserve (pay at the resort), view, cancel before check-in.
        Route::post('/resorts/{business}/reservations', [\App\Http\Controllers\Tourist\ResortReservationController::class, 'store'])->whereNumber('business')->middleware('throttle:10,1,resort-reserve');
        Route::get('/reservations/{booking}', [\App\Http\Controllers\Tourist\ResortReservationController::class, 'show'])->whereNumber('booking');
        Route::post('/reservations/{booking}/cancel', [\App\Http\Controllers\Tourist\ResortReservationController::class, 'cancel'])->whereNumber('booking')->middleware('throttle:20,1,resort-cancel');

        // Transport
        Route::get('/transport', [TransportController::class, 'index']);
        Route::get('/transport/active', [TransportController::class, 'active']);
        Route::get('/transport/penalties', [TransportController::class, 'penalties']);
        Route::post('/transport/estimate', [TransportController::class, 'estimate']);
        Route::get('/transport/vehicle-types', [TransportController::class, 'vehicleTypes']);
        Route::post('/transport/route', [TransportController::class, 'route']);
        Route::post('/transport/book', [TransportController::class, 'book']);
        Route::get('/transport/trip/{id}/status', [TransportController::class, 'tripStatus']);
        Route::get('/transport/trip/{id}/chat', [\App\Http\Controllers\RideChatController::class, 'touristIndex'])->whereNumber('id');
        Route::get('/transport/trip/{id}/chat/{conversation}/messages', [\App\Http\Controllers\RideChatController::class, 'touristMessages'])->whereNumber('id')->whereNumber('conversation');
        Route::post('/transport/trip/{id}/chat/{conversation}/messages', [\App\Http\Controllers\RideChatController::class, 'touristSend'])->whereNumber('id')->whereNumber('conversation')->middleware('throttle:30,1');
        Route::post('/transport/trip/{id}/chat/{conversation}/messages/read', [\App\Http\Controllers\RideChatController::class, 'touristRead'])->whereNumber('id')->whereNumber('conversation')->middleware('throttle:60,1');
        Route::post('/transport/trip/{id}/cancel', [TransportController::class, 'cancelTrip']);
        Route::post('/transport/trip/{id}/destination-change/preview', [TransportController::class, 'previewDestinationChange'])->middleware('throttle:20,1');
        Route::post('/transport/trip/{id}/destination-change', [TransportController::class, 'confirmDestinationChange'])->middleware('throttle:10,1');
        Route::post('/transport/trip/{id}/rate', [TransportController::class, 'rateTrip']);
        // SOS (2026-11-18): alerts the Bansud Tourism Office; the driver is never told.
        Route::post('/transport/trip/{id}/sos', [\App\Http\Controllers\SosController::class, 'touristRaise'])->middleware('throttle:20,1');
        Route::post('/transport/trip/{id}/sos/safe', [\App\Http\Controllers\SosController::class, 'touristSafe'])->middleware('throttle:10,1');

        // Transport — pickup & destination selection (local registry search)
        Route::get('/transport/locations/search', [TransportLocationController::class, 'search']);
        Route::get('/transport/locations/reverse-geocode', [TransportLocationController::class, 'reverseGeocode']);

        // Events (public — see public browse group above)

        // Favorites
        Route::get('/favorites', [FavoriteController::class, 'index']);
        Route::post('/favorites/toggle', [FavoriteController::class, 'toggle']);

        // Reviews
        Route::get('/reviews', [ReviewController::class, 'index']);

        // Messages
        Route::get('/messages', [MessageController::class, 'index']);
        Route::post('/messages', [MessageController::class, 'store']);

        // Chat per order: message a restaurant about one of your orders
        Route::get('/orders/{order}/chats', [\App\Http\Controllers\Tourist\OrderChatController::class, 'forOrder'])->whereNumber('order');
        Route::post('/orders/{order}/chats', [\App\Http\Controllers\Tourist\OrderChatController::class, 'open'])->whereNumber('order')->middleware('throttle:20,1');
        Route::get('/chats', [\App\Http\Controllers\Tourist\OrderChatController::class, 'index']);
        Route::get('/chats/{room}', [\App\Http\Controllers\Tourist\OrderChatController::class, 'show'])->whereNumber('room');
        Route::post('/chats/{room}/messages', [\App\Http\Controllers\Tourist\OrderChatController::class, 'send'])->whereNumber('room')->middleware('throttle:30,1');

        // Notifications
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::patch('/notifications/read-all', [NotificationController::class, 'readAll']);

        // History
        Route::get('/history', [HistoryController::class, 'index']);
        // My Orders: tabbed, item-by-item (To pay / Preparing / In transit / To receive / To review)
        Route::get('/orders', \App\Http\Controllers\Tourist\TouristOrderListController::class);
        // My Activities → Travels: municipalities visited (deliveries, stays, rides)
        Route::get('/travels', \App\Http\Controllers\Tourist\TouristTravelsController::class);

        // Profile
        Route::get('/profile', [TouristProfileController::class, 'show']);
        // Opt-in: share my live location with the tourism office (admin live map).
        Route::get('/location-sharing', [\App\Http\Controllers\Tourist\TouristLocationShareController::class, 'show']);
        Route::put('/location-sharing', [\App\Http\Controllers\Tourist\TouristLocationShareController::class, 'update']);
        Route::post('/location-sharing/ping', [\App\Http\Controllers\Tourist\TouristLocationShareController::class, 'ping'])->middleware('throttle:12,1');
        Route::put('/profile', [TouristProfileController::class, 'update']);
        Route::post('/profile/photo', [TouristProfileController::class, 'uploadPhoto']);
        Route::delete('/profile/photo', [TouristProfileController::class, 'deletePhoto']);
    });

    // ═══════════════════════════════════════════════════════════════════
    // Business Owner API
    // ═══════════════════════════════════════════════════════════════════
    Route::middleware('role:business_owner')->prefix('business-owner')->group(function () {
        // Profile & Account (accessible even when pending)
        Route::get('/profile', [BusinessOwnerProfileController::class, 'show']);
        Route::put('/profile', [BusinessOwnerProfileController::class, 'update']);
        Route::get('/account-status', [BusinessOwnerProfileController::class, 'accountStatus']);
        Route::put('/account-settings', [BusinessOwnerProfileController::class, 'updateSettings']);
        Route::get('/activity-logs', [BusinessOwnerProfileController::class, 'activityLogs']);

        // All other routes require approved account
        Route::middleware('business.approved')->group(function () {
            // Dashboard
            Route::get('/dashboard', [BusinessOwnerDashboardController::class, 'index']);
            Route::get('/dashboard/attraction/{business}', [BusinessOwnerDashboardController::class, 'attraction'])->whereNumber('business');
            Route::get('/dashboard/resort/{business}', [BusinessOwnerDashboardController::class, 'resort'])->whereNumber('business');

            // Notifications
            Route::get('/notifications', [BusinessOwnerNotificationController::class, 'index']);
            Route::get('/notifications/{id}', [BusinessOwnerNotificationController::class, 'show'])->whereNumber('id');
            Route::patch('/notifications/{id}/read', [BusinessOwnerNotificationController::class, 'markRead']);
            Route::patch('/notifications/read-all', [BusinessOwnerNotificationController::class, 'markAllRead']);

            // Notifications → Messages & Concerns (chat per order) and Reviews & Ratings
            Route::get('/conversations', [\App\Http\Controllers\BusinessOwner\BusinessOwnerConversationController::class, 'index']);
            Route::get('/conversations/{room}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerConversationController::class, 'show'])->whereNumber('room');
            Route::post('/conversations/{room}/messages', [\App\Http\Controllers\BusinessOwner\BusinessOwnerConversationController::class, 'send'])->whereNumber('room')->middleware('throttle:30,1');
            Route::get('/reviews', [\App\Http\Controllers\BusinessOwner\BusinessOwnerReviewController::class, 'index']);

            // Businesses
            Route::get('/businesses', [BusinessOwnerBusinessController::class, 'index'])->name('business-owner.businesses');
            Route::get('/businesses/create', [BusinessOwnerBusinessController::class, 'create'])->name('business-owner.businesses.create');
            Route::post('/businesses', [BusinessOwnerBusinessManageController::class, 'store'])->name('business-owner.businesses.store');
            Route::get('/businesses/switcher', [BusinessOwnerBusinessController::class, 'switcher']);
            Route::get('/businesses/document-requirements', [BusinessRegistrationController::class, 'getDocumentRequirements']);
            Route::get('/business-categories/{categoryId}/documents', [BusinessRegistrationController::class, 'getCategoryDocuments']);
            Route::get('/businesses/category-fields/{categoryId}', [BusinessRegistrationController::class, 'getCategoryFields']);
            Route::get('/businesses/barangays/{municipalityId}', [BusinessRegistrationController::class, 'getBarangays']);
            Route::get('/businesses/{business}', [BusinessOwnerBusinessManageController::class, 'show']);
            Route::put('/businesses/{business}', [BusinessOwnerBusinessManageController::class, 'update']);
            Route::put('/businesses/{business}/hours', [BusinessOwnerBusinessManageController::class, 'updateHours']);
            Route::put('/businesses/{business}/accept-settings', [BusinessOwnerBusinessManageController::class, 'updateAcceptSettings']);
            // Dynamic resort system (Stage 1): resort types + facilities
            Route::get('/businesses/{business}/resort-profile', [\App\Http\Controllers\ResortProfileController::class, 'show']);
            Route::put('/businesses/{business}/resort-profile', [\App\Http\Controllers\ResortProfileController::class, 'update']);
            // Dynamic resort system (Stage 4): bookable offerings
            Route::get('/businesses/{business}/resort-offerings', [\App\Http\Controllers\ResortOfferingController::class, 'index']);
            Route::post('/businesses/{business}/resort-offerings', [\App\Http\Controllers\ResortOfferingController::class, 'store']);
            Route::get('/businesses/{business}/resort-offerings/{offering}', [\App\Http\Controllers\ResortOfferingController::class, 'show']);
            Route::put('/businesses/{business}/resort-offerings/{offering}', [\App\Http\Controllers\ResortOfferingController::class, 'update']);
            Route::delete('/businesses/{business}/resort-offerings/{offering}', [\App\Http\Controllers\ResortOfferingController::class, 'destroy']);
            // Resort reservations Stage 6: availability calendar + blocked dates
            Route::get('/businesses/{business}/resort-availability', [\App\Http\Controllers\ResortAvailabilityController::class, 'ownerShow']);
            Route::get('/businesses/{business}/resort-blocked-dates', [\App\Http\Controllers\ResortAvailabilityController::class, 'blockedIndex']);
            Route::post('/businesses/{business}/resort-blocked-dates', [\App\Http\Controllers\ResortAvailabilityController::class, 'blockedStore'])->middleware('throttle:30,1');
            Route::delete('/businesses/{business}/resort-blocked-dates/{block}', [\App\Http\Controllers\ResortAvailabilityController::class, 'blockedDestroy'])->whereNumber('block');
            // Resort reservations Stage 7: the resort's cancellation policy
            Route::get('/businesses/{business}/resort-policy', [\App\Http\Controllers\ResortPolicyController::class, 'show']);
            Route::put('/businesses/{business}/resort-policy', [\App\Http\Controllers\ResortPolicyController::class, 'update'])->middleware('throttle:30,1');
            // Hotels Phase 2: physical rooms and their maintenance / out-of-order dates
            Route::get('/businesses/{business}/hotel-rooms', [\App\Http\Controllers\HotelRoomController::class, 'index']);
            Route::post('/businesses/{business}/hotel-rooms', [\App\Http\Controllers\HotelRoomController::class, 'store'])->middleware('throttle:30,1,hotel-rooms');
            Route::put('/businesses/{business}/hotel-rooms/{room}', [\App\Http\Controllers\HotelRoomController::class, 'update'])->whereNumber('room')->middleware('throttle:60,1,hotel-rooms-update');
            Route::delete('/businesses/{business}/hotel-rooms/{room}', [\App\Http\Controllers\HotelRoomController::class, 'destroy'])->whereNumber('room');
            Route::post('/businesses/{business}/hotel-rooms/{room}/maintenance', [\App\Http\Controllers\HotelRoomController::class, 'maintenanceStore'])->whereNumber('room')->middleware('throttle:30,1,hotel-room-maintenance');
            Route::delete('/businesses/{business}/hotel-room-maintenance/{maintenance}', [\App\Http\Controllers\HotelRoomController::class, 'maintenanceDestroy'])->whereNumber('maintenance');
            Route::put('/businesses/{business}/payment-methods', [BusinessOwnerBusinessManageController::class, 'updatePaymentMethods']);
            Route::get('/businesses/{business}/payments', [BusinessOwnerPaymentController::class, 'index']);
            Route::get('/businesses/{business}/payments/{order}', [BusinessOwnerPaymentController::class, 'show']);
            Route::get('/businesses/{business}/documents', [BusinessOwnerBusinessManageController::class, 'documents']);
            Route::post('/businesses/{business}/documents', [BusinessOwnerBusinessManageController::class, 'uploadDocument']);
            Route::delete('/businesses/{business}/documents/{businessDocument}', [BusinessOwnerBusinessManageController::class, 'deleteDocument']);
            Route::get('/businesses/{business}/gallery', [BusinessOwnerBusinessManageController::class, 'gallery']);
            Route::post('/businesses/{business}/gallery', [BusinessOwnerBusinessManageController::class, 'uploadGallery']);
            Route::put('/businesses/{business}/gallery/{businessMedia}', [BusinessOwnerBusinessManageController::class, 'updateMedia']);
            Route::patch('/businesses/{business}/gallery/{businessMedia}/feature', [BusinessOwnerBusinessManageController::class, 'toggleFeatured']);
            Route::patch('/businesses/{business}/gallery/{businessMedia}/visibility', [BusinessOwnerBusinessManageController::class, 'toggleVisibility']);
            Route::delete('/businesses/{business}/gallery/{businessMedia}', [BusinessOwnerBusinessManageController::class, 'deleteMedia']);
            Route::post('/businesses/{business}/gallery/video', [BusinessOwnerBusinessManageController::class, 'uploadVideo']);
            Route::put('/businesses/{business}/profile', [BusinessOwnerBusinessManageController::class, 'updateProfile']);
            Route::post('/businesses/{business}/logo', [BusinessOwnerBusinessManageController::class, 'uploadLogo']);
            Route::delete('/businesses/{business}/logo', [BusinessOwnerBusinessManageController::class, 'removeLogo']);
            Route::post('/businesses/{business}/cover-photo', [BusinessOwnerBusinessManageController::class, 'uploadCoverPhoto']);
            Route::delete('/businesses/{business}/cover-photo', [BusinessOwnerBusinessManageController::class, 'removeCoverPhoto']);
            Route::get('/businesses/{business}/verification', [BusinessOwnerBusinessManageController::class, 'verification']);
            Route::post('/businesses/{business}/verification/submit', [BusinessOwnerBusinessManageController::class, 'submitForReview']);
            Route::get('/businesses/{business}/reviews', [BusinessOwnerBusinessManageController::class, 'reviews']);

            // Menu Items (menu = offerings with type menu)
            Route::get('/menu', [BusinessOwnerMenuController::class, 'index']);
            Route::get('/menu/{id}', [BusinessOwnerMenuManageController::class, 'show']);
            Route::post('/menu', [BusinessOwnerMenuManageController::class, 'store']);
            Route::put('/menu/{id}', [BusinessOwnerMenuManageController::class, 'update']);
            Route::delete('/menu/{id}', [BusinessOwnerMenuManageController::class, 'destroy']);

            // Food (shortcut for creating food offerings)
            Route::post('/food', [BusinessOwnerFoodController::class, 'store']);

            // Offering Categories
            Route::get('/offerings/categories', [BusinessOwnerOfferingCategoryController::class, 'index']);
            Route::post('/offerings/categories', [BusinessOwnerOfferingCategoryController::class, 'store']);
            Route::put('/offerings/categories/{id}', [BusinessOwnerOfferingCategoryController::class, 'update']);
            Route::delete('/offerings/categories/{id}', [BusinessOwnerOfferingCategoryController::class, 'destroy']);

            // Offerings
            Route::get('/offerings', [BusinessOwnerOfferingController::class, 'index']);
            Route::get('/offerings/{offering}', [BusinessOwnerOfferingController::class, 'show']);
            Route::post('/offerings', [BusinessOwnerOfferingController::class, 'store']);
            Route::put('/offerings/{offering}', [BusinessOwnerOfferingController::class, 'update']);
            Route::delete('/offerings/{offering}', [BusinessOwnerOfferingController::class, 'destroy']);

            // Orders
            Route::get('/orders', [BusinessOwnerOrderController::class, 'index']);
            Route::get('/orders/deliveries', [BusinessOwnerOrderController::class, 'deliveryTracking']);
            Route::get('/orders/{order}', [BusinessOwnerOrderController::class, 'show']);
            Route::patch('/orders/{order}/status', [BusinessOwnerOrderController::class, 'updateStatus']);
            Route::post('/orders/{order}/start-preparation', [BusinessOwnerOrderController::class, 'startPreparation']);
            Route::post('/orders/{order}/mark-ready', [BusinessOwnerOrderController::class, 'markReady']);
            Route::post('/orders/{order}/cod-payment-received', [BusinessOwnerOrderController::class, 'codPaymentReceived']);
            // "Handed to rider" (Staff Management section 5): owner or staff record it; the rider still confirms pickup.
            Route::post('/orders/{order}/handover', [BusinessOwnerOrderController::class, 'handover']);
            Route::patch('/orders/{order}/items/{item}/status', [BusinessOwnerOrderController::class, 'updateItemStatus']);

            // Realtime socket room token (business:{id}) for the Zero-DB socket engine.
            Route::get('/socket/token', [SocketTokenController::class, 'businessToken']);

            // Preparation Prediction Settings + preparation countdown settings
            $prepCtrl = BusinessOwnerPreparationController::class;
            Route::get('/restaurants/{restaurant}/preparation-prediction/status', [$prepCtrl, 'predictionStatus']);
            Route::patch('/restaurants/{restaurant}/settings/preparation-prediction', [$prepCtrl, 'togglePrediction']);
            Route::get('/restaurants/{restaurant}/preparation-settings', [$prepCtrl, 'preparationSettings']);
            Route::patch('/restaurants/{restaurant}/settings/preparation', [$prepCtrl, 'updatePreparationSettings']);

            // Bookings
            Route::get('/bookings', [BusinessOwnerBookingController::class, 'index']);
            Route::get('/bookings/{booking}', [BusinessOwnerBookingController::class, 'show']);
            Route::patch('/bookings/{id}/status', [BusinessOwnerBookingManageController::class, 'updateStatus']);
            // Hotels Phase 3: physical rooms for a confirmed hotel reservation (own throttle keys).
            Route::get('/bookings/{booking}/rooms', [\App\Http\Controllers\HotelRoomAssignmentController::class, 'show'])->whereNumber('booking');
            Route::put('/bookings/{booking}/rooms', [\App\Http\Controllers\HotelRoomAssignmentController::class, 'update'])->whereNumber('booking')->middleware('throttle:60,1,hotel-room-assign');
            Route::post('/bookings/{booking}/rooms/auto', [\App\Http\Controllers\HotelRoomAssignmentController::class, 'auto'])->whereNumber('booking')->middleware('throttle:30,1,hotel-room-auto');
            Route::delete('/bookings/{booking}/rooms/{item}', [\App\Http\Controllers\HotelRoomAssignmentController::class, 'destroy'])->whereNumber('booking')->whereNumber('item')->middleware('throttle:60,1,hotel-room-unassign');

            // Promotions
            Route::get('/promotions', [BusinessOwnerPromotionController::class, 'index']);
            Route::get('/promotions/featured', [BusinessOwnerPromotionController::class, 'featured']);
            Route::get('/promotions/{id}', [BusinessOwnerPromotionManageController::class, 'show']);
            Route::post('/promotions', [BusinessOwnerPromotionController::class, 'store']);
            Route::put('/promotions/{promotion}', [BusinessOwnerPromotionController::class, 'update']);
            Route::delete('/promotions/{promotion}', [BusinessOwnerPromotionController::class, 'destroy']);

            // Dish sales (Promotions Part A): lower dish prices at checkout while they run.
            Route::get('/dish-sales', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'index']);
            Route::get('/dish-sales/dishes', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'dishes']);
            Route::get('/dish-sales/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'show'])->whereNumber('id');
            Route::middleware('throttle:30,1')->group(function () {
                Route::post('/dish-sales', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'store']);
                Route::put('/dish-sales/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'update'])->whereNumber('id');
                Route::post('/dish-sales/{id}/end', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'end'])->whereNumber('id');
                Route::delete('/dish-sales/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'destroy'])->whereNumber('id');
            });

            // Business posts (Promotions Part B): photos or one video, optionally linked to a sale.
            Route::get('/posts', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'index']);
            Route::get('/posts/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'show'])->whereNumber('id');
            Route::get('/posts/followers', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'followers']);
            Route::get('/posts/{id}/insights', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'insights'])->whereNumber('id');
            Route::get('/posts/{id}/comments', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'comments'])->whereNumber('id');
            Route::post('/posts/{id}/comments', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'comment'])->whereNumber('id')->middleware('throttle:20,1');
            Route::patch('/posts/{id}/comments/{comment}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'moderateComment'])->whereNumber('id')->whereNumber('comment');
            Route::delete('/posts/{id}/comments/{comment}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'destroyComment'])->whereNumber('id')->whereNumber('comment');
            Route::middleware('throttle:20,1')->group(function () {
                Route::post('/posts', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'store']);
                Route::post('/posts/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'update'])->whereNumber('id');
                Route::patch('/posts/{id}/status', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'status'])->whereNumber('id');
                Route::delete('/posts/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'destroy'])->whereNumber('id');
            });

            // Staff
            Route::get('/staff', [BusinessOwnerStaffController::class, 'index']);
            // Built-in roles for the business type + its own custom roles (Staff Management §6).
            Route::get('/staff/roles', [\App\Http\Controllers\BusinessOwner\BusinessOwnerRoleController::class, 'offered']);
            // Roles & Permissions page (Staff Management §6): owner only.
            Route::get('/roles', [\App\Http\Controllers\BusinessOwner\BusinessOwnerRoleController::class, 'index']);
            Route::post('/roles', [\App\Http\Controllers\BusinessOwner\BusinessOwnerRoleController::class, 'store'])->middleware('throttle:30,1');
            Route::put('/roles/{role}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerRoleController::class, 'update'])->whereNumber('role')->middleware('throttle:30,1');
            Route::delete('/roles/{role}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerRoleController::class, 'destroy'])->whereNumber('role')->middleware('throttle:30,1');
            Route::get('/staff/riders/{business}', [BusinessOwnerStaffController::class, 'getRiders']);
            // Staff Management Stage 1: overview, invitations, status, password reset link.
            Route::get('/staff/overview', [BusinessOwnerStaffController::class, 'overview']);
            Route::get('/staff/invitations', [BusinessOwnerStaffController::class, 'invitations']);
            Route::delete('/staff/invitations/{invitation}', [BusinessOwnerStaffController::class, 'revokeInvitation'])->whereNumber('invitation');
            Route::post('/staff', [BusinessOwnerStaffController::class, 'store'])->middleware('throttle:30,1');
            Route::get('/staff/{staff}', [BusinessOwnerStaffController::class, 'show'])->whereNumber('staff');
            Route::put('/staff/{staff}', [BusinessOwnerStaffController::class, 'update'])->whereNumber('staff');
            Route::patch('/staff/{staff}/status', [BusinessOwnerStaffController::class, 'updateStatus'])->whereNumber('staff');
            Route::post('/staff/{staff}/resend-invitation', [BusinessOwnerStaffController::class, 'resendInvitation'])->whereNumber('staff')->middleware('throttle:10,1');
            Route::post('/staff/{staff}/send-password-reset', [BusinessOwnerStaffController::class, 'sendPasswordReset'])->whereNumber('staff')->middleware('throttle:10,1');
            Route::delete('/staff/{staff}', [BusinessOwnerStaffController::class, 'destroy'])->whereNumber('staff');

            // Reports
            Route::get('/reports', [BusinessOwnerReportController::class, 'sales']);
            Route::get('/reports/sales', [BusinessOwnerReportController::class, 'sales']);
            Route::get('/reports/overview', [BusinessOwnerReportController::class, 'overview']);
            Route::get('/reports/orders', [BusinessOwnerReportController::class, 'orders']);
            Route::get('/reports/bookings', [BusinessOwnerReportController::class, 'bookings']);
            Route::get('/reports/cod-settlements', [BusinessOwnerReportController::class, 'codSettlements']);

            // Sales & Payments Dashboard
            $salesCtrl = BusinessOwnerSalesController::class;
            Route::get('/sales', [$salesCtrl, 'index']);
            Route::get('/sales/payments', [$salesCtrl, 'payments']);
            Route::get('/sales/summary', [$salesCtrl, 'summary']);

            // Archive Vault
            $archiveCtrl = BusinessOwnerArchiveController::class;
            Route::get('/archive', [$archiveCtrl, 'index']);
            Route::post('/archive/{type}/{id}/restore', [$archiveCtrl, 'restore']);
            Route::delete('/archive/{type}/{id}', [$archiveCtrl, 'destroy']);

            // Kitchen Display System
            $kitchenCtrl = BusinessOwnerKitchenController::class;
            Route::get('/kitchen/orders', [$kitchenCtrl, 'orders']);
            Route::patch('/kitchen/orders/{order}/status', [$kitchenCtrl, 'updateStatus']);
            Route::patch('/kitchen/orders/{order}/items/{item}/status', [$kitchenCtrl, 'updateItemStatus']);

            // Reports Export
            $exportCtrl = BusinessOwnerExportController::class;
            Route::get('/exports/pdf', [$exportCtrl, 'pdf']);
            Route::get('/exports/csv', [$exportCtrl, 'csv']);
            Route::get('/exports/excel', [$exportCtrl, 'excel']);

            // Expenses
            $expenseCtrl = BusinessOwnerExpenseController::class;
            Route::get('/expenses', [$expenseCtrl, 'index']);
            Route::get('/expenses/summary', [$expenseCtrl, 'summary']);
            Route::post('/expenses', [$expenseCtrl, 'store']);
            Route::get('/expenses/{expense}', [$expenseCtrl, 'show']);
            Route::put('/expenses/{expense}', [$expenseCtrl, 'update']);
            Route::delete('/expenses/{expense}', [$expenseCtrl, 'destroy']);
        });
    });

    // ═══════════════════════════════════════════════════════════════════
    // Staff API
    // ═══════════════════════════════════════════════════════════════════
    // Staff Management Stage 1 (docs/staff-management-plan.md): every route
    // needs an ACTIVE staff record (staff.active) and a permission
    // (staff.can). Order actions run the owner's canonical actions (rider
    // acceptance gate, accepted-order policy, unpaid checks) limited to the
    // staff member's own restaurant (staff.order).
    Route::middleware(['role:staff', 'staff.active'])->prefix('staff')->group(function () {
        $ctrl = StaffDashboardApiController::class;
        $orders = BusinessOwnerOrderController::class;
        Route::get('/me', [$ctrl, 'me']);
        Route::get('/dashboard', [$ctrl, 'dashboard']);

        // Their own profile: contact details, photo and password only (2026-11-24).
        $profile = \App\Http\Controllers\Api\StaffProfileController::class;
        Route::get('/profile', [$profile, 'show']);
        Route::put('/profile', [$profile, 'update'])->middleware('throttle:20,1');
        Route::post('/profile/photo', [$profile, 'uploadPhoto'])->middleware('throttle:10,1');
        Route::delete('/profile/photo', [$profile, 'deletePhoto'])->middleware('throttle:10,1');
        Route::put('/profile/password', [$profile, 'updatePassword'])->middleware('throttle:5,1');

        // The owner's Orders list and detail (2026-11-24), scoped to their restaurant.
        Route::get('/orders', [$orders, 'index'])->middleware('staff.can:orders.view');
        Route::get('/orders/{order}', [$orders, 'show'])->whereNumber('order')->middleware(['staff.can:orders.view', 'staff.order:shared']);
        // Whole-order actions (the owner's routed ones): only when every item
        // is this restaurant's. Cancelling also needs orders.reject.
        Route::middleware(['staff.can:orders.update', 'staff.order:whole'])->group(function () use ($orders) {
            Route::patch('/orders/{order}/status', [$orders, 'updateStatus'])->middleware('staff.can:orders.reject,status=cancelled');
            Route::post('/orders/{order}/start-preparation', [$orders, 'startPreparation']);
            Route::post('/orders/{order}/mark-ready', [$orders, 'markReady']);
        });
        // Item status: only this restaurant's items, also inside group checkouts.
        Route::patch('/orders/{order}/items/{item}/status', [$orders, 'updateItemStatus'])->middleware(['staff.can:orders.update', 'staff.order:item']);
        // Cash the restaurant received from the rider for the food (never the tourist's COD, never GCash).
        Route::post('/orders/{order}/cod-payment-received', [$orders, 'codPaymentReceived'])->middleware(['staff.can:payments.confirm_rider_cash', 'staff.order:shared']);
        // "Handed to rider" (Staff §5): a record only; the rider still confirms pickup.
        Route::post('/orders/{order}/handover', [$orders, 'handover'])->middleware(['staff.can:handover.confirm', 'staff.order:shared']);

        Route::get('/bookings', [$ctrl, 'bookings'])->middleware('staff.can:bookings.view');
        Route::patch('/bookings/{booking}/status', [$ctrl, 'updateBookingStatus'])->middleware('staff.can:bookings.update');

        // Staff §5: the owner's own controllers, scoped to the staff member's
        // restaurant (ActsForBusiness). Their one business, for the pages' selectors.
        Route::get('/businesses', [BusinessOwnerBusinessController::class, 'index']);

        // Menu manager (incl. photos and availability) — Menu & Promotions Staff.
        Route::get('/menu', [BusinessOwnerMenuController::class, 'index'])->middleware('staff.can:menu.view');
        Route::get('/menu/{id}', [BusinessOwnerMenuManageController::class, 'show'])->middleware('staff.can:menu.view');
        Route::post('/menu', [BusinessOwnerMenuManageController::class, 'store'])->middleware('staff.can:menu.manage');
        Route::put('/menu/{id}', [BusinessOwnerMenuManageController::class, 'update'])->middleware('staff.can:menu.manage');
        Route::delete('/menu/{id}', [BusinessOwnerMenuManageController::class, 'destroy'])->middleware('staff.can:menu.manage');
        Route::post('/food', [BusinessOwnerFoodController::class, 'store'])->middleware('staff.can:menu.manage');
        Route::get('/offerings/categories', [BusinessOwnerOfferingCategoryController::class, 'index'])->middleware('staff.can:menu.view');
        Route::post('/offerings/categories', [BusinessOwnerOfferingCategoryController::class, 'store'])->middleware('staff.can:menu.manage');

        // Promotions and discounts — Menu & Promotions Staff.
        Route::middleware('staff.can:promotions.manage')->group(function () {
            Route::get('/promotions', [BusinessOwnerPromotionController::class, 'index']);
            Route::get('/promotions/featured', [BusinessOwnerPromotionController::class, 'featured']);
            Route::get('/promotions/{id}', [BusinessOwnerPromotionManageController::class, 'show'])->whereNumber('id');
            Route::post('/promotions', [BusinessOwnerPromotionController::class, 'store']);
            Route::put('/promotions/{promotion}', [BusinessOwnerPromotionController::class, 'update']);
            Route::delete('/promotions/{promotion}', [BusinessOwnerPromotionController::class, 'destroy']);

            // Dish sales (Promotions Part A): lower dish prices at checkout while they run.
            Route::get('/dish-sales', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'index']);
            Route::get('/dish-sales/dishes', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'dishes']);
            Route::get('/dish-sales/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'show'])->whereNumber('id');
            Route::middleware('throttle:30,1')->group(function () {
                Route::post('/dish-sales', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'store']);
                Route::put('/dish-sales/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'update'])->whereNumber('id');
                Route::post('/dish-sales/{id}/end', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'end'])->whereNumber('id');
                Route::delete('/dish-sales/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerSaleController::class, 'destroy'])->whereNumber('id');
            });

            // Business posts (Promotions Part B): photos or one video, optionally linked to a sale.
            Route::get('/posts', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'index']);
            Route::get('/posts/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'show'])->whereNumber('id');
            Route::get('/posts/followers', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'followers']);
            Route::get('/posts/{id}/insights', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'insights'])->whereNumber('id');
            Route::get('/posts/{id}/comments', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'comments'])->whereNumber('id');
            Route::post('/posts/{id}/comments', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'comment'])->whereNumber('id')->middleware('throttle:20,1');
            Route::patch('/posts/{id}/comments/{comment}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'moderateComment'])->whereNumber('id')->whereNumber('comment');
            Route::delete('/posts/{id}/comments/{comment}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'destroyComment'])->whereNumber('id')->whereNumber('comment');
            Route::middleware('throttle:20,1')->group(function () {
                Route::post('/posts', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'store']);
                Route::post('/posts/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'update'])->whereNumber('id');
                Route::patch('/posts/{id}/status', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'status'])->whereNumber('id');
                Route::delete('/posts/{id}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerPostController::class, 'destroy'])->whereNumber('id');
            });
        });

        // Sales, earnings, reports, COD settlements, expenses — Finance Staff.
        // Expense deletion, payouts and bank details have no staff route (owner only).
        Route::middleware('staff.can:finance.view')->group(function () {
            Route::get('/reports', [BusinessOwnerReportController::class, 'sales']);
            Route::get('/reports/sales', [BusinessOwnerReportController::class, 'sales']);
            Route::get('/reports/overview', [BusinessOwnerReportController::class, 'overview']);
            Route::get('/reports/orders', [BusinessOwnerReportController::class, 'orders']);
            Route::get('/reports/bookings', [BusinessOwnerReportController::class, 'bookings']);
            Route::get('/reports/cod-settlements', [BusinessOwnerReportController::class, 'codSettlements']);
            Route::get('/sales', [BusinessOwnerSalesController::class, 'index']);
            Route::get('/sales/payments', [BusinessOwnerSalesController::class, 'payments']);
            Route::get('/sales/summary', [BusinessOwnerSalesController::class, 'summary']);
            Route::get('/expenses', [\App\Http\Controllers\BusinessOwner\BusinessOwnerExpenseController::class, 'index']);
            Route::get('/expenses/summary', [\App\Http\Controllers\BusinessOwner\BusinessOwnerExpenseController::class, 'summary']);
            Route::get('/expenses/{expense}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerExpenseController::class, 'show']);
        });
        Route::post('/expenses', [\App\Http\Controllers\BusinessOwner\BusinessOwnerExpenseController::class, 'store'])->middleware('staff.can:expenses.manage');
        Route::put('/expenses/{expense}', [\App\Http\Controllers\BusinessOwner\BusinessOwnerExpenseController::class, 'update'])->middleware('staff.can:expenses.manage');
    });

    // ═══════════════════════════════════════════════════════════════════
    // Rider API
    // ═══════════════════════════════════════════════════════════════════
    Route::middleware('role:rider')->prefix('rider')->group(function () {
        Route::get('/dashboard', [RiderController::class, 'dashboard']);
        Route::get('/profile', [RiderProfileController::class, 'show']);
        Route::put('/profile', [RiderProfileController::class, 'update']);
        Route::post('/profile/photo', [RiderProfileController::class, 'uploadPhoto']);

        // Onboarding: application → appointment → tracker (pending riders).
        Route::get('/onboarding', [\App\Http\Controllers\Rider\RiderOnboardingController::class, 'show']);
        Route::post('/onboarding/application', [\App\Http\Controllers\Rider\RiderOnboardingController::class, 'submitApplication'])->middleware('throttle:20,1');
        // Registration policy (2026-11-30): renewed / completed registration while it blocks activation.
        Route::post('/onboarding/registration', [\App\Http\Controllers\Rider\RiderOnboardingController::class, 'updateRegistration'])->middleware('throttle:10,1,rider-registration-update');
        Route::get('/onboarding/slots', [\App\Http\Controllers\Rider\RiderOnboardingController::class, 'slots']);
        Route::post('/onboarding/appointment', [\App\Http\Controllers\Rider\RiderOnboardingController::class, 'book'])->middleware('throttle:20,1');
        Route::delete('/onboarding/appointment', [\App\Http\Controllers\Rider\RiderOnboardingController::class, 'cancel']);
        Route::get('/earnings', [RiderController::class, 'earnings']);
        Route::get('/cash-fund/daily-receipt', [RiderPurchasingController::class, 'dailyCashReceipt']);
        Route::post('/cash-fund/daily-receipt/submissions', [RiderPurchasingController::class, 'submitDailyCashReconciliation']);
        Route::get('/earnings/{delivery}', [RiderController::class, 'earning']);
        Route::post('/availability/toggle', [RiderController::class, 'toggleAvailability']);
        Route::post('/service', [RiderController::class, 'switchService']);
        Route::patch('/auto-accept', [RiderController::class, 'switchAutoAccept']);
        Route::get('/deliveries/pending', [RiderDeliveryController::class, 'pending']);
        Route::get('/deliveries/{delivery}/offer', [RiderDeliveryController::class, 'offer']);
        Route::post('/deliveries/{delivery}/review', [RiderDeliveryController::class, 'review']);
        Route::patch('/deliveries/{delivery}/review', [RiderDeliveryController::class, 'renewReview']);
        Route::delete('/deliveries/{delivery}/review', [RiderDeliveryController::class, 'releaseReview']);
        Route::get('/deliveries/active', [RiderDeliveryController::class, 'active']);
        Route::get('/deliveries/completed', [RiderDeliveryController::class, 'completed']);
        Route::get('/deliveries/{delivery}/ride-chat', [\App\Http\Controllers\RideChatController::class, 'riderIndex'])->whereNumber('delivery');
        Route::get('/deliveries/{delivery}/ride-chat/messages', [\App\Http\Controllers\RideChatController::class, 'riderMessages'])->whereNumber('delivery');
        Route::post('/deliveries/{delivery}/ride-chat/messages', [\App\Http\Controllers\RideChatController::class, 'riderSend'])->whereNumber('delivery')->middleware('throttle:30,1');
        Route::post('/deliveries/{delivery}/ride-chat/read', [\App\Http\Controllers\RideChatController::class, 'riderRead'])->whereNumber('delivery')->middleware('throttle:60,1');
        Route::patch('/deliveries/{delivery}/status', [RiderDeliveryController::class, 'updateStatus']);
        Route::post('/deliveries/{delivery}/cancel-ride', [RiderDeliveryController::class, 'cancelRide']);
        // SOS (2026-11-18): alerts the Bansud Tourism Office; the customer is never told.
        Route::get('/deliveries/{delivery}/sos', [\App\Http\Controllers\SosController::class, 'riderShow']);
        Route::post('/deliveries/{delivery}/sos', [\App\Http\Controllers\SosController::class, 'riderRaise'])->middleware('throttle:20,1');
        Route::post('/deliveries/{delivery}/sos/safe', [\App\Http\Controllers\SosController::class, 'riderSafe'])->middleware('throttle:10,1');
        // Stage C (2026-11-18): the passenger's owed ₱50 cancellation fee, collected in cash at the drop-off.
        Route::post('/deliveries/{delivery}/cancellation-fee/collect', [\App\Http\Controllers\Rider\RiderCancellationFeeController::class, 'collect'])->middleware('throttle:20,1');
        Route::post('/deliveries/{delivery}/settle-cod', [RiderDeliveryController::class, 'settleCod']);
        Route::post('/deliveries/{delivery}/complete', [RiderDeliveryController::class, 'complete']);
        Route::get('/deliveries/{delivery}/purchases', [RiderPurchasingController::class, 'purchases']);
        Route::get('/deliveries/{delivery}/pickup-route', [RiderDeliveryController::class, 'pickupRoute']);
        Route::get('/deliveries/{delivery}/pickup-stops', [RiderPickupStopController::class, 'index']);
        Route::post('/deliveries/{delivery}/destination-change/acknowledge', [RiderDeliveryController::class, 'acknowledgeDestinationChange']);
        Route::post('/deliveries/{delivery}/ride-payment/cash', [RiderDeliveryController::class, 'switchRideToCash']);
        Route::post('/deliveries/{delivery}/pickup-stops/{business}/arrive', [RiderPickupStopController::class, 'arrive']);
        Route::post('/deliveries/{delivery}/pickup-stops/{business}/confirm', [RiderPickupStopController::class, 'confirm']);
        Route::post('/deliveries/{delivery}/purchases/{purchase}/mark', [RiderPurchasingController::class, 'mark']);
        Route::post('/deliveries/{delivery}/purchases/{purchase}/expense', [RiderPurchasingController::class, 'submitPurchaseExpense']);
        Route::post('/deliveries/{delivery}/purchasing-cash/receive', [RiderPurchasingController::class, 'confirmCashReceipt']);
        Route::get('/dispatch/pending-request', [RiderDispatchController::class, 'pendingRequest']);
        Route::get('/dispatch/offers', [RiderDispatchController::class, 'offers']);
        Route::get('/dispatch/board', [RiderDispatchController::class, 'board']);
        Route::get('/dispatch/eligibility', [RiderDispatchController::class, 'eligibility']);
        Route::get('/diagnostics', [RiderDiagnosticsController::class, 'show']);
        Route::post('/diagnostics/repair', [RiderDiagnosticsController::class, 'repair'])->middleware('throttle:10,1');
        Route::patch('/dispatch/accept', [RiderDispatchController::class, 'accept']);
        Route::patch('/dispatch/decline', [RiderDispatchController::class, 'decline']);
        Route::get('/map/location', [RiderMapController::class, 'location']);
        // My Destination: only offers on the way to a preferred end point.
        Route::get('/destination', [\App\Http\Controllers\Rider\RiderDestinationController::class, 'show']);
        Route::put('/destination', [\App\Http\Controllers\Rider\RiderDestinationController::class, 'update']);
        Route::delete('/destination', [\App\Http\Controllers\Rider\RiderDestinationController::class, 'destroy']);
        // Place search for picking the destination (same local registry + geocoder as ride booking).
        Route::get('/locations/search', [\App\Http\Controllers\Tourist\TransportLocationController::class, 'search']);
        Route::get('/locations/reverse-geocode', [\App\Http\Controllers\Tourist\TransportLocationController::class, 'reverseGeocode']);
        Route::post('/map/location', [RiderMapController::class, 'updateLocation']);
        Route::get('/messages', [MessageController::class, 'index']);

        // Payouts
        Route::get('/payouts/available', [RiderPayoutController::class, 'available']);
        Route::get('/payouts', [RiderPayoutController::class, 'index']);
        Route::post('/payouts/request', [RiderPayoutController::class, 'request']);
        Route::get('/payouts/{payout}', [RiderPayoutController::class, 'show']);
        Route::post('/payouts/{payout}/cancel', [RiderPayoutController::class, 'cancel']);
        // Stage D2 (§P.5/§P.6): earnings statement and cancellation compensation payouts.
        // (not /earnings/statement: the earlier /earnings/{delivery} route would capture it)
        Route::get('/earnings-statement', [RiderPayoutController::class, 'statement']);
        Route::get('/compensation-payouts', [RiderPayoutController::class, 'compensationPayouts']);
        Route::post('/compensation-payouts/{payout}/cancel', [RiderPayoutController::class, 'cancelCompensationPayout'])->whereNumber('payout');
    });

    // ═══════════════════════════════════════════════════════════════════
    // Admin API
    // ═══════════════════════════════════════════════════════════════════
    Route::middleware('role:bansud_tourism_office')->prefix('admin')->group(function () {
        // Dashboard
        Route::get('/dashboard', [AdminDashboardController::class, 'index']);
        // Business-intelligence dashboard (period filters, popularity, finance).
        Route::get('/dashboard/analytics', [\App\Http\Controllers\Admin\AdminAnalyticsController::class, 'index']);
        Route::get('/platform-expenses', [\App\Http\Controllers\Admin\AdminAnalyticsController::class, 'expenses']);
        Route::post('/platform-expenses', [\App\Http\Controllers\Admin\AdminAnalyticsController::class, 'storeExpense']);
        Route::delete('/platform-expenses/{expense}', [\App\Http\Controllers\Admin\AdminAnalyticsController::class, 'destroyExpense'])->whereNumber('expense');
        Route::get('/map-data', [AdminMapController::class, 'index']);

        // Bansud Tourism Office profile (logo, cover, contact details).
        // POST because the payload is multipart (image uploads).
        Route::get('/profile', [AdminOfficeProfileController::class, 'show']);
        Route::post('/profile', [AdminOfficeProfileController::class, 'update'])->middleware('throttle:30,1');

        // Users
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::get('/users/{user}', [AdminUserController::class, 'show']);
        Route::put('/users/{user}', [AdminUserController::class, 'update']);
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy']);
        Route::post('/users/{user}/approve', [AdminUserController::class, 'approve']);
        Route::post('/users/{user}/reject', [AdminUserController::class, 'reject']);
        Route::post('/users/{user}/suspend', [AdminUserController::class, 'suspend']);
        Route::post('/users/{user}/archive', [AdminUserController::class, 'archive']);
        Route::post('/users/{user}/restore', [AdminUserController::class, 'restore']);
        Route::post('/users/{user}/reset-password', [AdminUserController::class, 'resetPassword']);

        // Tourists (filtered users)
        Route::get('/tourists', [AdminUserController::class, 'index']);

        // Roles
        Route::get('/roles', [AdminRoleController::class, 'index']);

        // Businesses
        Route::get('/businesses', [AdminBusinessController::class, 'index']);
        Route::get('/businesses/{business}', [AdminBusinessController::class, 'show']);
        Route::post('/businesses/{business}/approve', [AdminBusinessController::class, 'approve']);
        Route::post('/businesses/{business}/reject', [AdminBusinessController::class, 'reject']);
        Route::post('/businesses/{business}/suspend', [AdminBusinessController::class, 'suspend']);
        Route::put('/businesses/{business}/documents/{document}/review', [AdminBusinessController::class, 'reviewDocument']);

        // Business Categories
        Route::get('/business-categories', [AdminBusinessCategoryController::class, 'index']);
        Route::post('/business-categories', [AdminBusinessCategoryController::class, 'store']);
        Route::put('/business-categories/{category}', [AdminBusinessCategoryController::class, 'update']);
        Route::post('/business-categories/{category}/archive', [AdminBusinessCategoryController::class, 'archive']);
        Route::post('/business-categories/{category}/unarchive', [AdminBusinessCategoryController::class, 'unarchive']);

        // Category Documents
        Route::post('/business-categories/{category}/documents', [AdminBusinessCategoryController::class, 'addDocument']);
        Route::put('/business-categories/{category}/documents/{document}', [AdminBusinessCategoryController::class, 'updateDocument']);
        Route::post('/business-categories/{category}/documents/{document}/archive', [AdminBusinessCategoryController::class, 'archiveDocument']);
        Route::post('/business-categories/{category}/documents/{document}/unarchive', [AdminBusinessCategoryController::class, 'unarchiveDocument']);
        Route::post('/business-categories/{category}/documents/{document}/toggle-required', [AdminBusinessCategoryController::class, 'toggleRequired']);

        // Municipalities (District Super Admin manages every municipality and
        // its Municipality Tourism Admin accounts).
        Route::get('/municipalities', [AdminMunicipalityController::class, 'index']);
        Route::post('/municipalities', [AdminMunicipalityController::class, 'store']);
        Route::get('/municipalities/{municipality}', [AdminMunicipalityController::class, 'show']);
        Route::put('/municipalities/{municipality}', [AdminMunicipalityController::class, 'update']);
        Route::delete('/municipalities/{municipality}', [AdminMunicipalityController::class, 'destroy']);
        Route::post('/municipalities/{municipality}/admins', [AdminMunicipalityController::class, 'storeAdmin'])->middleware('throttle:30,1');
        Route::delete('/municipalities/{municipality}/admins/{user}', [AdminMunicipalityController::class, 'removeAdmin']);
        // All municipal Tourism Office accounts in one place.
        Route::get('/municipality-accounts', [AdminMunicipalityController::class, 'accounts']);
        Route::post('/municipality-accounts', [AdminMunicipalityController::class, 'storeAccount'])->middleware('throttle:30,1');
        Route::post('/municipality-accounts/{user}/assign', [AdminMunicipalityController::class, 'assignAccount'])->whereNumber('user');

        // Riders
        Route::get('/riders', [AdminRiderController::class, 'index']);
        Route::get('/riders/fares', [AdminRiderController::class, 'fareSettings']);
        Route::put('/riders/fares', [AdminRiderController::class, 'updateFareSettings']);
        Route::get('/riders/ride-fares', [AdminRiderController::class, 'rideFareSettings']);
        Route::put('/riders/ride-fares', [AdminRiderController::class, 'updateRideFareSettings']);
        // Earnings Stage 1 (2026-11-24, §R2): district defaults, Bansud's own rates, view every town.
        Route::get('/commission-rates', [\App\Http\Controllers\Admin\AdminCommissionRateController::class, 'index']);
        Route::put('/commission-rates', [\App\Http\Controllers\Admin\AdminCommissionRateController::class, 'updateDistrict'])->middleware('throttle:30,1');
        Route::put('/commission-rates/municipalities/{municipality}', [\App\Http\Controllers\Admin\AdminCommissionRateController::class, 'updateTown'])->whereNumber('municipality')->middleware('throttle:30,1');
        Route::get('/riders/{rider}', [AdminRiderController::class, 'show']);
        Route::put('/riders/{rider}/municipality', [AdminRiderController::class, 'updateMunicipality']);
        Route::put('/riders/{rider}/vehicle', [AdminRiderController::class, 'updateVehicle']);
        Route::get('/riders/{rider}/records', [AdminRiderController::class, 'records']);
        Route::post('/riders/{rider}/approve', [AdminRiderController::class, 'approve']);
        Route::post('/riders/{rider}/reject', [AdminRiderController::class, 'reject']);
        Route::post('/riders/{rider}/suspend', [AdminRiderController::class, 'suspend']);
        // Rider Payouts (admin review workflow)
        Route::get('/payouts', [AdminPayoutController::class, 'index']);
        Route::get('/payouts/summary', [AdminPayoutController::class, 'summary']);
        Route::post('/payouts/{payout}/validate', [AdminPayoutController::class, 'validateNow']);
        Route::get('/rider-earnings/{earning}/ledger', [\App\Http\Controllers\Admin\AdminRiderEarningController::class, 'show']);
        Route::post('/rider-earnings/{earning}/adjust', [\App\Http\Controllers\Admin\AdminRiderEarningController::class, 'adjust']);
        Route::get('/integrity/orders/{order}', [\App\Http\Controllers\Admin\AdminTransactionIntegrityController::class, 'show'])->whereNumber('order');
        Route::post('/integrity/orders/{order}/verify', [\App\Http\Controllers\Admin\AdminTransactionIntegrityController::class, 'verify'])->whereNumber('order');
        Route::get('/payouts/{payout}', [AdminPayoutController::class, 'show']);
        Route::post('/payouts/{payout}/approve', [AdminPayoutController::class, 'approve']);
        Route::post('/payouts/{payout}/reject', [AdminPayoutController::class, 'reject']);
        Route::post('/payouts/{payout}/mark-paid', [AdminPayoutController::class, 'markPaid']);
        Route::post('/payouts/{payout}/start-review', [AdminPayoutController::class, 'startReview']);
        Route::post('/payouts/{payout}/mark-failed', [AdminPayoutController::class, 'markFailed']);
        Route::get('/payouts/{payout}/proof', [AdminPayoutController::class, 'proof']);
        Route::get('/payouts/{payout}/earnings/{earning}', [AdminPayoutController::class, 'investigate']);
        // Stage D2: cancellation compensation paid on its own; rider statements.
        Route::get('/compensation-payouts', [\App\Http\Controllers\Admin\AdminCompensationPayoutController::class, 'index']);
        Route::get('/compensation-payouts/{payout}', [\App\Http\Controllers\Admin\AdminCompensationPayoutController::class, 'show'])->whereNumber('payout');
        Route::post('/compensation-payouts/{payout}/start-review', [\App\Http\Controllers\Admin\AdminCompensationPayoutController::class, 'startReview'])->whereNumber('payout');
        Route::post('/compensation-payouts/{payout}/approve', [\App\Http\Controllers\Admin\AdminCompensationPayoutController::class, 'approve'])->whereNumber('payout');
        Route::post('/compensation-payouts/{payout}/reject', [\App\Http\Controllers\Admin\AdminCompensationPayoutController::class, 'reject'])->whereNumber('payout');
        Route::post('/compensation-payouts/{payout}/mark-paid', [\App\Http\Controllers\Admin\AdminCompensationPayoutController::class, 'markPaid'])->whereNumber('payout');
        Route::post('/compensation-payouts/{payout}/mark-failed', [\App\Http\Controllers\Admin\AdminCompensationPayoutController::class, 'markFailed'])->whereNumber('payout');
        Route::get('/riders/{rider}/statement', [\App\Http\Controllers\Admin\AdminCompensationPayoutController::class, 'riderStatement'])->whereNumber('rider');

        // Purchasing-cash (COD)
        Route::post('/deliveries/{delivery}/issue-purchasing-cash', [AdminPurchasingCashController::class, 'issue']);
        Route::post('/deliveries/{delivery}/purchasing-cash/additional', [AdminPurchasingCashController::class, 'issueAdditional']);
        // Daily cash advance (2026-11-08): issued once per day, remitted after.
        Route::get('/cash-advances', [AdminPurchasingCashController::class, 'advanceOverview']);
        Route::post('/riders/{rider}/cash-fund/advances', [AdminPurchasingCashController::class, 'recordAdvance']);
        Route::get('/riders/{rider}/cash-fund', [AdminPurchasingCashController::class, 'riderLedger']);
        Route::get('/riders/{rider}/cash-fund/daily-receipt', [AdminPurchasingCashController::class, 'riderDailyReceipt']);
        Route::post('/riders/{rider}/cash-fund/returns', [AdminPurchasingCashController::class, 'recordCashFundReturn']);
        Route::post('/riders/{rider}/cash-fund/returns/{movement}/reverse', [AdminPurchasingCashController::class, 'reverseCashFundReturn']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/movements', [AdminPurchasingCashController::class, 'recordDailyCashMovement']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/verify', [AdminPurchasingCashController::class, 'verifyDailyCashReconciliation']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/close', [AdminPurchasingCashController::class, 'closeDailyCashReconciliation']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/corrections/{correction}/review', [AdminPurchasingCashController::class, 'reviewDailyCashCorrection']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/corrections/{correction}/close', [AdminPurchasingCashController::class, 'closeDailyCashCorrection']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/movements/{movement}/reverse', [AdminPurchasingCashController::class, 'reverseDailyCashMovement']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/movements/{movement}/adjust', [AdminPurchasingCashController::class, 'adjustDailyCashMovement']);
        Route::get('/deliveries/{delivery}/purchases/{purchase}/expenses', [AdminPurchasingCashController::class, 'purchaseExpenses']);
        Route::post('/deliveries/{delivery}/purchases/{purchase}/expenses/{expense}/{decision}', [AdminPurchasingCashController::class, 'reviewPurchaseExpense']);
        Route::get('/deliveries/{delivery}/purchases/{purchase}/expenses/{expense}/receipt', [AdminPurchasingCashController::class, 'purchaseReceipt']);

        // Reports
        Route::get('/reports', [AdminReportController::class, 'system']);
        Route::get('/reports/summary', [AdminReportController::class, 'system']);
        Route::get('/reports/system', [AdminReportController::class, 'system']);
        Route::get('/reports/tourism', [AdminReportController::class, 'tourism']);
        Route::get('/reports/business', [AdminReportController::class, 'business']);
        Route::get('/reports/cod-settlements', [AdminReportController::class, 'codSettlements']);
        // Municipality Transaction Reports (docs/municipality-reports-plan.md): all real towns.
        Route::get('/reports/transactions', [\App\Http\Controllers\Admin\AdminTransactionReportController::class, 'index']);
        Route::get('/reports/transactions/export', [\App\Http\Controllers\Admin\AdminTransactionReportController::class, 'export'])->middleware('throttle:10,1');

        // POS & Sales (read-only Tourism Office sales monitoring)
        Route::get('/pos/sales', [AdminPosSalesController::class, 'sales']);
        Route::get('/pos/sales/summary', [AdminPosSalesController::class, 'summary']);
        Route::get('/pos/sales/transactions', [AdminPosSalesController::class, 'transactions']);
        Route::get('/pos/sales/by-business', [AdminPosSalesController::class, 'byBusiness']);
        Route::get('/pos/sales/trend', [AdminPosSalesController::class, 'trend']);

        // Audit Logs
        Route::get('/audit-logs', [AdminAuditLogController::class, 'index']);

        // Notifications
        Route::get('/notifications', [AdminNotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [AdminNotificationController::class, 'unreadCount']);
        Route::post('/notifications/{id}/read', [AdminNotificationController::class, 'markRead'])->whereNumber('id');
        Route::post('/notifications/mark-all-read', [AdminNotificationController::class, 'markAllRead']);

        // System maintenance notices (sent to business owners, riders, tourists or everyone)
        Route::get('/system-notices', [\App\Http\Controllers\Admin\AdminSystemNoticeController::class, 'index']);
        Route::post('/system-notices', [\App\Http\Controllers\Admin\AdminSystemNoticeController::class, 'store'])->middleware('throttle:10,1');
        Route::post('/system-notices/{notice}/cancel', [\App\Http\Controllers\Admin\AdminSystemNoticeController::class, 'cancel'])->whereNumber('notice');

        // System
        Route::get('/system/config', [AdminSystemController::class, 'config']);
        Route::get('/system/backup', [AdminSystemController::class, 'backup']);
        Route::post('/system/backup', [AdminSystemController::class, 'createBackup']);
        Route::delete('/system/backup/{id}', [AdminSystemController::class, 'deleteBackup']);
        Route::get('/system/security', [AdminSystemController::class, 'security']);
        Route::get('/system/security/logs', [AdminSystemController::class, 'securityLogs']);
        Route::get('/system/ocr-settings', [AdminSystemController::class, 'ocrSettings']);
        Route::put('/system/ocr-settings', [AdminSystemController::class, 'updateOcrSettings']);
        // SMS: credits, sending numbers and a test text (token stays in .env; 2026-12-05).
        Route::get('/system/sms', [\App\Http\Controllers\Admin\AdminSmsController::class, 'show'])->middleware('throttle:30,1,admin-sms');
        Route::post('/system/sms/test', [\App\Http\Controllers\Admin\AdminSmsController::class, 'test'])->middleware('throttle:3,1,admin-sms-test');
        // System Diagnostics: detect failures; fixes come from a fixed allow-list.
        Route::get('/system/diagnostics', [\App\Http\Controllers\Admin\AdminSystemDiagnosticsController::class, 'index'])->middleware('throttle:30,1');
        Route::post('/system/diagnostics/fix', [\App\Http\Controllers\Admin\AdminSystemDiagnosticsController::class, 'fix'])->middleware('throttle:20,1');
        // Incident history: every recorded failure, with filters and fix records.
        Route::get('/system/incidents', [\App\Http\Controllers\Admin\AdminIncidentController::class, 'index']);
        Route::get('/system/incidents/{incident}', [\App\Http\Controllers\Admin\AdminIncidentController::class, 'show'])->whereNumber('incident');
        Route::post('/system/incidents/{incident}/resolve', [\App\Http\Controllers\Admin\AdminIncidentController::class, 'resolve'])->whereNumber('incident')->middleware('throttle:60,1');
        Route::post('/system/incidents/{incident}/dismiss', [\App\Http\Controllers\Admin\AdminIncidentController::class, 'dismiss'])->whereNumber('incident')->middleware('throttle:60,1');
        Route::post('/system/incidents/{incident}/reopen', [\App\Http\Controllers\Admin\AdminIncidentController::class, 'reopen'])->whereNumber('incident')->middleware('throttle:60,1');

        // Trip diagnostics (2026-11-12): canonical path, safe fixes, step resets.
        Route::get('/deliveries/{delivery}/diagnostics', [\App\Http\Controllers\Admin\AdminTripDiagnosticsController::class, 'show'])->whereNumber('delivery');
        Route::post('/deliveries/{delivery}/diagnostics/fix', [\App\Http\Controllers\Admin\AdminTripDiagnosticsController::class, 'fix'])->whereNumber('delivery')->middleware('throttle:20,1');
        Route::post('/deliveries/{delivery}/diagnostics/reset', [\App\Http\Controllers\Admin\AdminTripDiagnosticsController::class, 'reset'])->whereNumber('delivery')->middleware('throttle:20,1');

        // Live Monitoring
        Route::get('/live/deliveries', [AdminLiveController::class, 'deliveries']);
        Route::get('/live/riders', [AdminLiveController::class, 'riders']);
        Route::get('/live/tourists', [AdminLiveController::class, 'tourists']);
        Route::get('/live/sos', [AdminLiveController::class, 'sos']);
        Route::get('/live/sos/summary', [AdminLiveController::class, 'sosSummary']);
        // Ride cancellation penalties (Stage C2, 2026-11-18): list; waive with a reason.
        Route::get('/ride-penalties', [\App\Http\Controllers\Admin\AdminRidePenaltyController::class, 'index']);
        Route::post('/ride-penalties/{penalty}/waive', [\App\Http\Controllers\Admin\AdminRidePenaltyController::class, 'waive'])->whereNumber('penalty')->middleware('throttle:30,1');
        // Stage D1 (§P): cash receipts, advances (two-person over the threshold), refunds.
        Route::get('/ride-penalties/cash-to-receive', [\App\Http\Controllers\Admin\AdminRidePenaltyController::class, 'cashToReceive']);
        Route::post('/ride-penalties/cash-receipts', [\App\Http\Controllers\Admin\AdminRidePenaltyController::class, 'recordCashReceipt'])->middleware('throttle:30,1');
        Route::post('/ride-penalties/{penalty}/advance', [\App\Http\Controllers\Admin\AdminRidePenaltyController::class, 'advance'])->whereNumber('penalty')->middleware('throttle:30,1');
        Route::post('/ride-penalties/{penalty}/refund', [\App\Http\Controllers\Admin\AdminRidePenaltyController::class, 'refund'])->whereNumber('penalty')->middleware('throttle:30,1');
        Route::post('/ride-compensations/{compensation}/approve-advance', [\App\Http\Controllers\Admin\AdminRidePenaltyController::class, 'approveAdvance'])->whereNumber('compensation')->middleware('throttle:30,1');
        Route::post('/live/sos/{id}/acknowledge', [AdminLiveController::class, 'acknowledgeSos'])->whereNumber('id');
        Route::post('/live/sos/{id}/respond', [AdminLiveController::class, 'respondSos'])->whereNumber('id');
        Route::post('/live/sos/{id}/resolve', [AdminLiveController::class, 'resolveSos'])->whereNumber('id');
    });

    // ═══════════════════════════════════════════════════════════════════
    // Rider onboarding — Tourism Office side (municipal office: own
    // municipality; Bansud super admin: ?municipality_id=, default Bansud).
    // ═══════════════════════════════════════════════════════════════════
    Route::middleware('role:tourism_office,bansud_tourism_office')->prefix('onboarding-office')->group(function () {
        $c = \App\Http\Controllers\OnboardingOfficeController::class;
        Route::get('/availability', [$c, 'availability']);
        Route::put('/availability/{date}', [$c, 'setAvailability']);
        Route::get('/affected', [$c, 'affected']);
        Route::post('/affected/reschedule', [$c, 'rescheduleAffected']);
        Route::get('/schedules', [$c, 'schedules']);
        Route::patch('/schedules/{schedule}', [$c, 'updateSchedule'])->whereNumber('schedule');
        Route::get('/appointments', [$c, 'appointments']);
        Route::get('/applicants', [$c, 'applicants']);
        Route::get('/applicants/{rider}', [$c, 'applicant'])->whereNumber('rider');
        Route::post('/applicants/{rider}/check-in', [$c, 'checkIn'])->whereNumber('rider');
        Route::post('/applicants/{rider}/no-show', [$c, 'noShow'])->whereNumber('rider');
        Route::post('/applicants/{rider}/interview', [$c, 'interview'])->whereNumber('rider');
        Route::post('/applicants/{rider}/attendance', [$c, 'attendance'])->whereNumber('rider');
        Route::post('/applicants/{rider}/assessment', [$c, 'assessment'])->whereNumber('rider');
        Route::post('/applicants/{rider}/decision', [$c, 'decision'])->whereNumber('rider');
        Route::post('/applicants/{rider}/requirements/verify', [$c, 'verifyRequirements'])->whereNumber('rider');
        Route::post('/applicants/{rider}/requirements/return', [$c, 'returnRequirements'])->whereNumber('rider');
        // Rider onboarding Phase A (R6): allow a plate another active rider uses (reason required, audited).
        Route::post('/applicants/{rider}/plate-override', [$c, 'plateOverride'])->whereNumber('rider')->middleware('throttle:20,1,onboarding-plate-override');
        Route::post('/applicants/{rider}/quick-approve', [$c, 'quickApprove'])->whereNumber('rider');
        Route::post('/applicants/{rider}/reschedule', [$c, 'reschedule'])->whereNumber('rider');
    });

    // ═══════════════════════════════════════════════════════════════════
    // Municipal Tourism Office API — one municipality's own business owners,
    // businesses, riders and tourists. Scope comes from the account
    // (users.municipality_id) via `municipal.scope`, never from the client.
    // ═══════════════════════════════════════════════════════════════════
    Route::middleware(['role:tourism_office', 'municipal.scope'])->prefix('municipal')->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\Municipal\MunicipalDashboardController::class, 'index']);
        Route::get('/dashboard/analytics', [\App\Http\Controllers\Municipal\MunicipalDashboardController::class, 'analytics']);

        Route::get('/business-owners', [\App\Http\Controllers\Municipal\MunicipalBusinessOwnerController::class, 'index']);
        Route::get('/business-owners/{owner}', [\App\Http\Controllers\Municipal\MunicipalBusinessOwnerController::class, 'show'])->whereNumber('owner');
        Route::post('/business-owners/{owner}/{action}', [\App\Http\Controllers\Municipal\MunicipalBusinessOwnerController::class, 'moderate'])
            ->whereNumber('owner')->whereIn('action', ['approve', 'reject', 'suspend', 'reactivate']);

        Route::get('/businesses', [\App\Http\Controllers\Municipal\MunicipalBusinessController::class, 'index']);
        Route::get('/businesses/{business}', [\App\Http\Controllers\Municipal\MunicipalBusinessController::class, 'show'])->whereNumber('business');
        Route::put('/businesses/{business}/documents/{document}/review', [\App\Http\Controllers\Municipal\MunicipalBusinessController::class, 'reviewDocument'])
            ->whereNumber('business')->whereNumber('document');
        Route::post('/businesses/{business}/{action}', [\App\Http\Controllers\Municipal\MunicipalBusinessController::class, 'moderate'])
            ->whereNumber('business')->whereIn('action', ['approve', 'reject', 'suspend']);

        Route::get('/riders', [\App\Http\Controllers\Municipal\MunicipalRiderController::class, 'index']);
        Route::get('/riders/{rider}', [\App\Http\Controllers\Municipal\MunicipalRiderController::class, 'show'])->whereNumber('rider');
        Route::post('/riders/{rider}/{action}', [\App\Http\Controllers\Municipal\MunicipalRiderController::class, 'moderate'])
            ->whereNumber('rider')->whereIn('action', ['approve', 'reject', 'suspend', 'reactivate']);

        Route::get('/tourists', [\App\Http\Controllers\Municipal\MunicipalTouristController::class, 'index']);
        Route::get('/tourists/{tourist}', [\App\Http\Controllers\Municipal\MunicipalTouristController::class, 'show'])->whereNumber('tourist');

        Route::get('/documents', [\App\Http\Controllers\Municipal\MunicipalDocumentController::class, 'index']);
        Route::get('/reports', [\App\Http\Controllers\Municipal\MunicipalReportController::class, 'index']);
        // Municipality Transaction Reports: this office's own town only (403 + log for any other).
        Route::get('/reports/transactions', [\App\Http\Controllers\Municipal\MunicipalTransactionReportController::class, 'index']);
        Route::get('/reports/transactions/export', [\App\Http\Controllers\Municipal\MunicipalTransactionReportController::class, 'export'])->middleware('throttle:10,1');
        Route::get('/activity-logs', [\App\Http\Controllers\Municipal\MunicipalActivityLogController::class, 'index']);
        Route::get('/profile', [\App\Http\Controllers\Municipal\MunicipalProfileController::class, 'show']);
        // POST because the payload is multipart (image uploads).
        Route::post('/profile', [\App\Http\Controllers\Municipal\MunicipalProfileController::class, 'update'])->middleware('throttle:30,1');
        // Earnings Stage 1 (2026-11-24, §R2): this town's own commission rates.
        Route::get('/commission-rates', [\App\Http\Controllers\Municipal\MunicipalCommissionRateController::class, 'show']);
        Route::put('/commission-rates', [\App\Http\Controllers\Municipal\MunicipalCommissionRateController::class, 'update'])->middleware('throttle:30,1');

        // ─── Live operations (Municipal Office plan Stage 2) ───────────
        // The Bansud controllers, scoped by `municipal.scope`: map, deliveries and
        // live riders/tourists for this municipality; rider cash for its own riders
        // (RiderCashFundService limits every action to the officer's municipality).
        Route::get('/map-data', [AdminMapController::class, 'index']);
        Route::get('/live/deliveries', [AdminLiveController::class, 'deliveries']);
        Route::get('/live/riders', [AdminLiveController::class, 'riders']);
        Route::get('/live/tourists', [AdminLiveController::class, 'tourists']);
        Route::post('/deliveries/{delivery}/issue-purchasing-cash', [AdminPurchasingCashController::class, 'issue']);

        // SOS (Municipal Office plan Stage 3, decision D1): this municipality's alerts;
        // Bansud sees every alert on /admin/live/sos and can take any over.
        Route::get('/live/sos', [AdminLiveController::class, 'sos']);
        Route::get('/live/sos/summary', [AdminLiveController::class, 'sosSummary']);
        Route::post('/live/sos/{id}/acknowledge', [AdminLiveController::class, 'acknowledgeSos'])->whereNumber('id');
        Route::post('/live/sos/{id}/respond', [AdminLiveController::class, 'respondSos'])->whereNumber('id');
        Route::post('/live/sos/{id}/resolve', [AdminLiveController::class, 'resolveSos'])->whereNumber('id');

        // Cashouts (Municipal Office plan Stage 4, decision D2): review, approve and reject
        // this municipality's riders' cashouts. No mark-paid / mark-failed: the Bansud
        // Tourism Office sends every GCash payment.
        Route::get('/payouts', [AdminPayoutController::class, 'index']);
        Route::get('/payouts/summary', [AdminPayoutController::class, 'summary']);
        Route::get('/payouts/{payout}', [AdminPayoutController::class, 'show']);
        Route::post('/payouts/{payout}/validate', [AdminPayoutController::class, 'validateNow']);
        Route::post('/payouts/{payout}/start-review', [AdminPayoutController::class, 'startReview']);
        Route::post('/payouts/{payout}/approve', [AdminPayoutController::class, 'approve']);
        Route::post('/payouts/{payout}/reject', [AdminPayoutController::class, 'reject']);
        Route::get('/payouts/{payout}/proof', [AdminPayoutController::class, 'proof']);
        Route::get('/payouts/{payout}/earnings/{earning}', [AdminPayoutController::class, 'investigate']);

        // Notifications and notices (Municipal Office plan Stage 5, decision D4): the
        // officer's own inbox; Bansud's notices plus this town's local notices, sent to
        // its own business owners, staff and riders.
        Route::get('/notifications', [AdminNotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [AdminNotificationController::class, 'unreadCount']);
        Route::post('/notifications/{id}/read', [AdminNotificationController::class, 'markRead'])->whereNumber('id');
        Route::post('/notifications/mark-all-read', [AdminNotificationController::class, 'markAllRead']);
        Route::get('/system-notices', [\App\Http\Controllers\Admin\AdminSystemNoticeController::class, 'index']);
        Route::post('/system-notices', [\App\Http\Controllers\Admin\AdminSystemNoticeController::class, 'store'])->middleware('throttle:10,1');
        Route::post('/system-notices/{notice}/cancel', [\App\Http\Controllers\Admin\AdminSystemNoticeController::class, 'cancel'])->whereNumber('notice');

        Route::get('/cash-advances', [AdminPurchasingCashController::class, 'advanceOverview']);
        Route::post('/riders/{rider}/cash-fund/advances', [AdminPurchasingCashController::class, 'recordAdvance']);
        Route::get('/riders/{rider}/cash-fund', [AdminPurchasingCashController::class, 'riderLedger']);
        Route::get('/riders/{rider}/cash-fund/daily-receipt', [AdminPurchasingCashController::class, 'riderDailyReceipt']);
        Route::post('/riders/{rider}/cash-fund/returns', [AdminPurchasingCashController::class, 'recordCashFundReturn']);
        Route::post('/riders/{rider}/cash-fund/returns/{movement}/reverse', [AdminPurchasingCashController::class, 'reverseCashFundReturn']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/movements', [AdminPurchasingCashController::class, 'recordDailyCashMovement']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/verify', [AdminPurchasingCashController::class, 'verifyDailyCashReconciliation']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/close', [AdminPurchasingCashController::class, 'closeDailyCashReconciliation']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/corrections/{correction}/review', [AdminPurchasingCashController::class, 'reviewDailyCashCorrection']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/corrections/{correction}/close', [AdminPurchasingCashController::class, 'closeDailyCashCorrection']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/movements/{movement}/reverse', [AdminPurchasingCashController::class, 'reverseDailyCashMovement']);
        Route::post('/riders/{rider}/cash-fund/daily-receipt/{reconciliation}/movements/{movement}/adjust', [AdminPurchasingCashController::class, 'adjustDailyCashMovement']);
    });

    // ═══════════════════════════════════════════════════════════════════
    // Tourism Office API
    // ═══════════════════════════════════════════════════════════════════
    Route::middleware('role:tourism_office,bansud_tourism_office')->prefix('tourism-office')->group(function () {
        // District-wide aggregates: Bansud only (municipal offices use /municipal/dashboard and /municipal/reports).
        Route::get('/dashboard', [TourismOfficeFullController::class, 'dashboard'])->middleware('role:bansud_tourism_office');
        Route::get('/business-owners', [BusinessOwnerApprovalController::class, 'index']);
        Route::get('/business-owners/{id}', [TourismOfficeFullController::class, 'showBusinessOwner']);
        Route::patch('/business-owners/{id}/status', [TourismOfficeFullController::class, 'updateBusinessOwnerStatus']);
        Route::get('/reports', [TourismOfficeFullController::class, 'reports'])->middleware('role:bansud_tourism_office');

        // ─── Municipalities (for forms) ────────────────────────────────
        Route::get('/municipalities', function () {
            $municipalities = \App\Models\Municipality::select('id', 'name')->orderBy('name')->get();
            return response()->json(['success' => true, 'data' => $municipalities]);
        });

        // ─── Tourism Management ────────────────────────────────────────
        // Municipal Office plan Stage 0: Bansud manages every municipality; a municipal
        // office only reads and writes its own (municipality from the account, never the request).
        Route::middleware('municipal.scope:district')->group(function () {
            Route::get('/management/dashboard', [TourismManagementController::class, 'dashboard']);

            // Destinations
            Route::get('/destinations', [TourismManagementController::class, 'indexDestinations']);
            Route::get('/destinations/{id}', [TourismManagementController::class, 'showDestination']);
            Route::post('/destinations', [TourismManagementController::class, 'storeDestination']);
            Route::put('/destinations/{id}', [TourismManagementController::class, 'updateDestination']);
            Route::delete('/destinations/{id}', [TourismManagementController::class, 'destroyDestination']);

            // Events
            Route::get('/events', [TourismManagementController::class, 'indexEvents']);
            Route::get('/events/{id}', [TourismManagementController::class, 'showEvent']);
            Route::post('/events', [TourismManagementController::class, 'storeEvent']);
            Route::put('/events/{id}', [TourismManagementController::class, 'updateEvent']);
            Route::delete('/events/{id}', [TourismManagementController::class, 'destroyEvent']);

            // Announcements
            Route::get('/announcements', [TourismManagementController::class, 'indexAnnouncements']);
            Route::get('/announcements/{id}', [TourismManagementController::class, 'showAnnouncement']);
            Route::post('/announcements', [TourismManagementController::class, 'storeAnnouncement']);
            Route::put('/announcements/{id}', [TourismManagementController::class, 'updateAnnouncement']);
            Route::delete('/announcements/{id}', [TourismManagementController::class, 'destroyAnnouncement']);
        });

        // Categories
        Route::get('/categories', [TourismManagementController::class, 'indexCategories']);
        // Platform-wide taxonomy and settings: Bansud Tourism Office only.
        Route::middleware('role:bansud_tourism_office')->group(function () {
            Route::post('/categories', [TourismManagementController::class, 'storeCategory']);
            Route::delete('/categories/{id}', [TourismManagementController::class, 'destroyCategory']);
        });

        // ─── Landing Page Content ─────────────────────────────────────
        Route::get('/landing-content', [LandingContentController::class, 'index']);
        Route::put('/landing-content', [LandingContentController::class, 'update'])->middleware('role:bansud_tourism_office');

        // ─── Document Management ────────────────────────────────────────
        Route::get('/documents', [TourismOfficeDocumentController::class, 'indexDocuments']);
        Route::middleware('role:bansud_tourism_office')->group(function () {
            Route::post('/documents', [TourismOfficeDocumentController::class, 'storeDocument']);
            Route::put('/documents/{id}', [TourismOfficeDocumentController::class, 'updateDocument']);
            Route::delete('/documents/{id}', [TourismOfficeDocumentController::class, 'destroyDocument']);
        });

        // Category-Document assignments
        Route::get('/category-documents', [TourismOfficeDocumentController::class, 'indexCategories']);
        Route::get('/category-documents/{id}', [TourismOfficeDocumentController::class, 'showCategory']);
        Route::middleware('role:bansud_tourism_office')->group(function () {
            Route::post('/category-documents/{categoryId}/documents', [TourismOfficeDocumentController::class, 'addCategoryDocument']);
            Route::put('/category-documents/{categoryId}/documents/{documentId}', [TourismOfficeDocumentController::class, 'updateCategoryDocument']);
            Route::delete('/category-documents/{categoryId}/documents/{documentId}', [TourismOfficeDocumentController::class, 'removeCategoryDocument']);
        });
    });
});
