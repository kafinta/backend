<?php

namespace App\Http\Controllers;
use App\Http\Controllers\ImprovedController;

use App\Models\Category;
use App\Models\Role;
use App\Models\Seller;
use App\Services\FileService;
use App\Services\EmailService;
use App\Services\PaystackPaymentService;
use App\Services\SmsOtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Controller for handling seller registration and management
 *
 * This controller provides endpoints for the step-by-step seller onboarding process,
 * including phone verification, business profile updates, and KYC verification.
 */
class SellerController extends ImprovedController
{
    protected $fileService;
    protected $emailService;
    protected $paystackPaymentService;
    protected $smsOtpService;

    public function __construct(
        FileService $fileService,
        EmailService $emailService,
        PaystackPaymentService $paystackPaymentService,
        SmsOtpService $smsOtpService
    ) {
        $this->middleware(['auth:sanctum']);
        $this->fileService = $fileService;
        $this->emailService = $emailService;
        $this->paystackPaymentService = $paystackPaymentService;
        $this->smsOtpService = $smsOtpService;
    }

    /**
     * Consolidated onboarding submission: saves business profile and seller agreement
     * in a single step, and completes seller activation when email and phone are verified.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function onboard(Request $request)
    {
        try {
            $rules = array_merge($this->profileValidationRules(), [
                'agreement_accepted' => 'required|boolean|in:1,true',
                'agreement_version' => 'required|string|max:50',
            ]);

            $validator = Validator::make($request->all(), $rules);
            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            $category = $this->resolveBusinessCategory($request);
            if (!$category) {
                return $this->respondWithValidationError([
                    'business_category_id' => ['Selected business category is invalid. Choose a valid category from /api/categories.'],
                ], 422);
            }

            $user = auth()->user();
            $seller = DB::transaction(function () use ($request, $category, $user) {
                $seller = $this->getOrCreateSeller($user->id);
                $this->applyBusinessProfile($seller, $request, $category, $user);
                $this->applySellerAgreement($seller, $request);
                $seller->save();
                return $seller;
            });

            $seller->load('category:id,name,slug');

            if ($this->areRequiredStepsCompleted($seller, $user)) {
                $result = $this->finalizeOnboarding($seller, $user);
                $pendingOptional = $result['pending_optional_steps'];
                $message = 'Seller onboarding completed successfully! You can now start selling.';
                if (!empty($pendingOptional)) {
                    $message .= ' Complete KYC verification to earn the verified badge and unlock payout withdrawals.';
                }

                return $this->respondWithSuccess($message, 200, [
                    'seller' => $result['seller'],
                    'onboarding_completed' => true,
                    'is_seller' => true,
                    'is_verified' => (bool) $result['seller']->is_verified,
                    'missing_required_steps' => [],
                    'pending_optional_steps' => $pendingOptional,
                ]);
            }

            return $this->respondWithSuccess(
                'Business profile and agreement saved. Complete the remaining required verification steps to activate your store.',
                200,
                [
                    'seller' => $seller,
                    'onboarding_completed' => false,
                    'is_seller' => $user->hasRole('seller'),
                    'is_verified' => (bool) $seller->is_verified,
                    'missing_required_steps' => $this->missingRequiredStepNames($seller, $user),
                    'pending_optional_steps' => [],
                ]
            );
        } catch (\Exception $e) {
            Log::error('Consolidated seller onboarding error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id()
            ]);

            return $this->respondWithError('Error saving onboarding details: ' . $e->getMessage(), 500);
        }
    }



    /**
     * Dispatch an SMS verification OTP to the seller's phone number.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function sendPhoneOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone_number' => ['nullable', 'string', 'min:7', 'max:20', 'regex:/^\+?[0-9\s\-()]+$/'],
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            $user = auth()->user();
            $seller = $this->getOrCreateSeller($user->id);
            $phone = trim((string) ($request->input('phone_number') ?: $seller->phone_number ?: $user->phone_number));

            if ($phone === '') {
                return $this->respondWithValidationError([
                    'phone_number' => ['A phone number is required to send a verification code.'],
                ], 422);
            }

            $dispatch = $this->smsOtpService->sendOtp($user, $phone);

            return $this->respondWithSuccess('Verification code sent successfully', 200, $dispatch);
        } catch (InvalidArgumentException $e) {
            return $this->respondWithError($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Log::error('SMS OTP dispatch error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);

            return $this->respondWithError('Unable to send verification code: ' . $e->getMessage(), 502);
        }
    }

    /**
     * Verify seller's phone number using an SMS OTP code.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function verifyPhone(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone_number' => ['required', 'string', 'min:7', 'max:20', 'regex:/^\+?[0-9\s\-()]+$/'],
                'verification_code' => 'required|string|digits:6',
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            $user = auth()->user();
            $seller = $this->getOrCreateSeller($user->id);

            $verifiedPhone = $this->smsOtpService->verifyOtp(
                $user,
                $request->phone_number,
                $request->verification_code
            );

            // Update seller's phone number
            $seller->phone_number = $verifiedPhone;
            $seller->phone_verified_at = now();
            $seller->save();

            // Update user's phone number if needed
            if ($user->phone_number !== $verifiedPhone) {
                $user->phone_number = $verifiedPhone;
                $user->save();
            }

            return $this->respondWithSuccess('Phone number verified successfully', 200, [
                'seller' => $seller,
                'phone_verified_at' => $seller->phone_verified_at
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->respondWithError($e->getMessage(), 422);
        } catch (\Exception $e) {
            Log::error('Phone verification error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id()
            ]);

            return $this->respondWithError('Error verifying phone: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update seller's business profile
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateProfile(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), $this->profileValidationRules());

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            $category = $this->resolveBusinessCategory($request);
            if (!$category) {
                return $this->respondWithValidationError([
                    'business_category_id' => ['Selected business category is invalid. Choose a valid category from /api/categories.'],
                ], 422);
            }

            // Get or create seller record
            $user = auth()->user();
            $seller = $this->getOrCreateSeller($user->id);
            $this->applyBusinessProfile($seller, $request, $category, $user);
            $seller->save();
            $seller->load('category:id,name,slug');

            return $this->respondWithSuccess('Business profile updated successfully', 200, [
                'seller' => $seller,
                'profile_completed_at' => $seller->profile_completed_at
            ]);
        } catch (\Exception $e) {
            Log::error('Profile update error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id()
            ]);

            return $this->respondWithError('Error updating profile: ' . $e->getMessage(), 500);
        }
    }

    protected function profileValidationRules(): array
    {
        return [
            'business_name' => 'required|string|max:255',
            'business_description' => 'nullable|string',
            'business_address' => 'required|string',
            'city' => 'nullable|string|max:120',
            'state' => 'nullable|string|max:120',
            'business_category_id' => 'required_without:business_category|nullable|integer|exists:categories,id',
            'business_category' => 'required_without:business_category_id|nullable|string|max:255',
            'years_in_business' => 'nullable|integer|min:0|max:100',
            'business_website' => 'nullable|url|max:255',
            'phone_number' => ['nullable', 'string', 'min:7', 'max:20', 'regex:/^\+?[0-9\s\-()]+$/'],
        ];
    }

    protected function applyBusinessProfile(Seller $seller, Request $request, Category $category, $user): void
    {
        $seller->business_name = $request->business_name;
        $seller->business_description = $request->business_description;
        $seller->business_address = $request->business_address;
        if ($request->has('city')) {
            $seller->city = $request->city;
        }
        if ($request->has('state')) {
            $seller->state = $request->state;
        }
        if ($request->has('years_in_business')) {
            $seller->years_in_business = $request->filled('years_in_business') ? (int) $request->years_in_business : null;
        }

        // Align business category with the canonical Category record while keeping display name in sync
        $seller->business_category_id = $category->id;
        $seller->business_category = $category->name;
        $seller->business_website = $request->business_website;

        if ($request->filled('phone_number')) {
            $normalizedNewPhone = $this->smsOtpService->normalizePhone($request->phone_number);
            $normalizedExisting = $this->smsOtpService->normalizePhone((string) $seller->phone_number);
            if ($normalizedExisting !== '' && $normalizedNewPhone !== $normalizedExisting) {
                $seller->phone_verified_at = null;
            }
            $seller->phone_number = $normalizedNewPhone;
            if ($user && $user->phone_number !== $normalizedNewPhone) {
                $user->phone_number = $normalizedNewPhone;
                $user->save();
            }
        }

        $seller->profile_completed_at = now();
    }

    protected function applySellerAgreement(Seller $seller, Request $request): void
    {
        $seller->agreement_accepted = true;
        $seller->agreement_version = $request->agreement_version;
        $seller->agreement_ip_address = $request->ip();
        $seller->agreement_accepted_at = now();
        $seller->agreement_completed_at = now();
    }

    /**
     * Resolve a Category model from business_category_id or legacy business_category string (id, slug, or name).
     */
    protected function resolveBusinessCategory(Request $request): ?Category
    {
        if ($request->filled('business_category_id')) {
            return Category::find((int) $request->input('business_category_id'));
        }

        $raw = trim((string) $request->input('business_category', ''));
        if ($raw === '') {
            return null;
        }

        if (ctype_digit($raw)) {
            return Category::find((int) $raw);
        }

        return Category::where('slug', $raw)
            ->orWhereRaw('LOWER(name) = ?', [Str::lower($raw)])
            ->first();
    }

    /**
     * Verify seller's KYC documents
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function verifyKYC(Request $request)
    {
        try {
            // Clean the input data (trim whitespace)
            $cleanedData = $request->all();
            if (isset($cleanedData['id_type'])) {
                $cleanedData['id_type'] = trim($cleanedData['id_type']);
            }
            if (isset($cleanedData['id_number'])) {
                $cleanedData['id_number'] = trim($cleanedData['id_number']);
            }

            if (!$request->hasFile('id_document')) {
                return $this->respondWithValidationError([
                    'id_document' => ['ID document is required'],
                ], 422);
            }

            $isMultiUpload = is_array($request->file('id_document'));
            $rules = [
                'id_type' => 'required|string|max:255',
                'id_number' => 'nullable|string',
            ];
            if ($isMultiUpload) {
                $rules['id_document'] = 'required|array|min:1|max:2';
                $rules['id_document.*'] = 'file|mimes:jpeg,png,jpg,pdf|max:2048';
            } else {
                $rules['id_document'] = 'required|file|mimes:jpeg,png,jpg,pdf|max:2048';
            }

            $validator = Validator::make($cleanedData, $rules);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Get or create seller record
            $seller = $this->getOrCreateSeller(auth()->id());

            // Handle file upload(s)
            $documentPaths = [];
            if ($request->hasFile('id_document')) {
                $files = $request->file('id_document');

                // Handle both single file and array of files
                if (!is_array($files)) {
                    $files = [$files];
                }

                foreach ($files as $file) {
                    $documentPath = $this->fileService->uploadFile(
                        $file,
                        'seller-documents',
                        null,
                        'local'
                    );

                    if (!$documentPath) {
                        return $this->respondWithError('Failed to upload document', 500);
                    }

                    $documentPaths[] = $documentPath;
                }
            }

            // For backward compatibility, store the first document in the main field
            $primaryDocumentPath = !empty($documentPaths) ? $documentPaths[0] : null;

            // Update KYC information
            $seller->id_type = $cleanedData['id_type'];
            $seller->id_number = $cleanedData['id_number'] ?? null;
            $seller->id_document = $primaryDocumentPath;
            $seller->id_documents = $documentPaths;

            // Set status to pending — admin must approve before kyc_verified_at is set
            $seller->kyc_status = 'pending';
            $seller->kyc_verified_at = null;
            $seller->kyc_rejection_reason = null;
            $seller->save();

            return $this->respondWithSuccess('KYC verification submitted successfully', 200, [
                'seller' => $seller,
                'kyc_status' => $seller->kyc_status,
                'kyc_verified_at' => $seller->kyc_verified_at
            ]);
        } catch (\Exception $e) {
            Log::error('KYC verification error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id()
            ]);

            return $this->respondWithError('Error verifying KYC: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Accept seller agreement
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function acceptAgreement(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'agreement_accepted' => 'required|boolean|in:1,true',
                'agreement_version' => 'required|string',
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Get or create seller record
            $seller = $this->getOrCreateSeller(auth()->id());

            // Update agreement information
            $this->applySellerAgreement($seller, $request);
            $seller->save();

            return $this->respondWithSuccess('Seller agreement accepted successfully', 200, [
                'seller' => $seller,
                'agreement_completed_at' => $seller->agreement_completed_at
            ]);
        } catch (\Exception $e) {
            Log::error('Agreement acceptance error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id()
            ]);

            return $this->respondWithError('Error accepting agreement: ' . $e->getMessage(), 500);
        }
    }



    /**
     * List banks supported by Paystack for seller payout setup.
     * GET /api/seller/banks
     */
    public function listBanks(Request $request)
    {
        try {
            $country = (string) $request->query('country', 'nigeria');
            $banks = $this->paystackPaymentService->listBanks($country);

            return $this->respondWithSuccess('Banks retrieved successfully', 200, [
                'banks' => $banks,
            ]);
        } catch (\Throwable $e) {
            return $this->respondWithError('Unable to fetch supported banks: ' . $e->getMessage(), 502);
        }
    }

    /**
     * Verify a seller's bank account via Paystack before saving payout details.
     * POST /api/seller/resolve-bank
     */
    public function resolveBankAccount(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'account_number' => ['required', 'string', 'regex:/^[0-9]{8,20}$/'],
            'bank_code' => 'required|string|max:50',
        ]);

        if ($validator->fails()) {
            return $this->respondWithValidationError($validator->errors(), 422);
        }

        try {
            $resolved = $this->paystackPaymentService->resolveBankAccount(
                $request->input('account_number'),
                $request->input('bank_code')
            );

            return $this->respondWithSuccess('Bank account resolved successfully', 200, $resolved);
        } catch (\Throwable $e) {
            return $this->respondWithError($e->getMessage(), 422);
        }
    }

    /**
     * Update payment information
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updatePaymentInfo(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'payment_method' => 'nullable|string|in:bank_transfer',
                'bank_name' => 'required|string|max:255',
                'bank_account_number' => ['required', 'string', 'regex:/^[0-9]{8,20}$/'],
                'bank_account_name' => 'nullable|string|max:255',
                'bank_code' => 'required_without:bank_routing_number|nullable|string|max:50',
                'bank_routing_number' => 'required_without:bank_code|nullable|string|max:255',
                'verify_with_paystack' => 'nullable|boolean',
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Get or create seller record
            $seller = $this->getOrCreateSeller(auth()->id());
            if (!$seller->phone_verified_at) {
                return $this->respondWithError(
                    'Verify your phone number via SMS OTP before saving bank payout details.',
                    422
                );
            }

            $bankCode = trim((string) $request->input('bank_code', $request->input('bank_routing_number')));
            $accountNumber = trim((string) $request->input('bank_account_number'));
            $accountName = trim((string) $request->input('bank_account_name', ''));

            if ($accountName === '' || $request->boolean('verify_with_paystack')) {
                try {
                    $resolved = $this->paystackPaymentService->resolveBankAccount($accountNumber, $bankCode);
                    $accountName = $resolved['account_name'];
                } catch (\Throwable $e) {
                    return $this->respondWithValidationError([
                        'bank_account_number' => [$e->getMessage()],
                    ], 422);
                }
            }

            // Store Nigerian bank transfer payout details
            $seller->payment_method = 'bank_transfer';
            $seller->bank_name = $request->bank_name;
            $seller->bank_account_number = $accountNumber;
            $seller->bank_account_name = $accountName;
            $seller->bank_code = $bankCode;
            $seller->bank_routing_number = $request->input('bank_routing_number', $bankCode);
            $seller->paypal_email = null;

            // Mark payment info as completed
            $seller->payment_info_completed_at = now();
            $seller->save();

            return $this->respondWithSuccess('Payment information updated successfully', 200, [
                'seller' => $seller,
                'payment_info_completed_at' => $seller->payment_info_completed_at
            ]);
        } catch (\Exception $e) {
            Log::error('Payment info update error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id()
            ]);

            return $this->respondWithError('Error updating payment information: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Complete the seller onboarding process
     * Requires all required steps to be completed
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function completeOnboarding()
    {
        try {
            // Get seller record
            $seller = Seller::where('user_id', auth()->id())->first();
            $user = auth()->user();

            if (!$seller) {
                return $this->respondWithError('Seller profile not found', 404);
            }

            // Check if all required steps are completed
            if (!$this->areRequiredStepsCompleted($seller, $user)) {
                $missingSteps = $this->missingRequiredStepNames($seller, $user, true);

                return $this->respondWithError(
                    'Required steps must be completed: ' . implode(', ', $missingSteps),
                    422
                );
            }

            $result = $this->finalizeOnboarding($seller, $user);
            $pendingOptionalSteps = $result['pending_optional_steps'];

            $message = 'Seller onboarding completed successfully! You can now start selling.';
            if (!empty($pendingOptionalSteps)) {
                $message .= ' You can complete these optional steps later: ' . implode(', ', $pendingOptionalSteps);
            }

            return $this->respondWithSuccess($message, 200, [
                'seller' => $result['seller'],
                'is_seller' => true,
                'is_verified' => (bool) $result['seller']->is_verified,
                'pending_optional_steps' => $pendingOptionalSteps
            ]);
        } catch (\Exception $e) {
            Log::error('Onboarding completion error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id()
            ]);

            return $this->respondWithError('Error completing onboarding: ' . $e->getMessage(), 500);
        }
    }

    protected function finalizeOnboarding(Seller $seller, $user): array
    {
        if (!$seller->onboarding_completed_at) {
            $seller->onboarding_completed_at = now();
            $seller->save();
        }

        // Assign seller role to user; is_verified remains reserved for KYC approval
        $sellerRole = Role::where('slug', 'seller')->firstOrFail();
        $user->roles()->syncWithoutDetaching([$sellerRole->id]);

        $pendingOptionalSteps = [];
        if (!$seller->phone_verified_at) {
            $pendingOptionalSteps[] = 'phone verification';
        }
        if ($seller->kyc_status !== 'approved' && !$seller->kyc_verified_at) {
            $pendingOptionalSteps[] = 'KYC verification';
        }
        if (!$seller->payment_info_completed_at) {
            $pendingOptionalSteps[] = 'payment information';
        }

        return [
            'seller' => $seller,
            'pending_optional_steps' => $pendingOptionalSteps,
        ];
    }

    protected function missingRequiredStepNames(Seller $seller, $user, bool $lowercase = false): array
    {
        $missing = [];
        if (!$user->email_verified_at) {
            $missing[] = $lowercase ? 'email verification' : 'Email verification';
        }
        if (!$seller->profile_completed_at || (!$seller->business_category_id && !$seller->business_category)) {
            $missing[] = $lowercase ? 'business profile' : 'Business profile';
        }
        if (!$seller->agreement_completed_at) {
            $missing[] = $lowercase ? 'seller agreement' : 'Seller agreement';
        }

        return $missing;
    }

    /**
     * Get seller onboarding progress with detailed step information
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getProgress()
    {
        try {
            // Get or create seller record
            $seller = $this->getOrCreateSeller(auth()->id());
            $user = auth()->user();

            // Get step details with benefits and motivations
            $requiredSteps = [
                [
                    'id' => 'email_verification',
                    'name' => 'Email Verification',
                    'completed' => $user->email_verified_at ? true : false,
                    'required' => true,
                    'benefit' => 'Secure your account and receive important notifications',
                    'estimated_time' => '2 minutes'
                ],
                [
                    'id' => 'profile_completion',
                    'name' => 'Business Profile',
                    'completed' => ($seller->profile_completed_at && ($seller->business_category_id || $seller->business_category)) ? true : false,
                    'required' => true,
                    'benefit' => 'Help customers find and trust your business',
                    'estimated_time' => '5 minutes'
                ],
                [
                    'id' => 'agreement_acceptance',
                    'name' => 'Seller Agreement',
                    'completed' => $seller->agreement_completed_at ? true : false,
                    'required' => true,
                    'benefit' => 'Understand your rights and responsibilities as a seller',
                    'estimated_time' => '3 minutes'
                ]
            ];

            $optionalSteps = [
                [
                    'id' => 'phone_verification',
                    'name' => 'Phone Verification',
                    'completed' => $seller->phone_verified_at ? true : false,
                    'required' => false,
                    'benefit' => 'Confirm phone ownership via SMS OTP to unlock bank payout setup and withdrawals',
                    'estimated_time' => '2 minutes'
                ],
                [
                    'id' => 'kyc_verification',
                    'name' => 'KYC Verification',
                    'completed' => ($seller->kyc_status === 'approved' || $seller->kyc_verified_at) ? true : false,
                    'status' => $seller->kyc_status ?? ($seller->kyc_verified_at ? 'approved' : 'none'),
                    'rejection_reason' => $seller->kyc_rejection_reason,
                    'required' => false,
                    'benefit' => 'Earn the verified badge and unlock payout withdrawals',
                    'estimated_time' => '10 minutes'
                ],
                [
                    'id' => 'payment_information',
                    'name' => 'Payment Information',
                    'completed' => $seller->payment_info_completed_at ? true : false,
                    'required' => false,
                    'benefit' => 'Start receiving payments from your sales',
                    'estimated_time' => '5 minutes'
                ],
                [
                    'id' => 'social_media',
                    'name' => 'Business Social Media',
                    'completed' => $seller->social_media_completed_at ? true : false,
                    'required' => false,
                    'benefit' => 'Showcase your business and build customer trust through social presence',
                    'estimated_time' => '3 minutes'
                ]
            ];

            // Check if seller can complete onboarding
            $canComplete = $this->canCompleteOnboarding($seller, $user);

            // Get missing required steps
            $missingRequiredSteps = $canComplete ? [] : $this->missingRequiredStepNames($seller, $user);

            // Get completed steps
            $completedSteps = $this->getCompletedSteps($seller, $user);

            // Enhanced progress visualization
            $requiredCompleted = count(array_filter($requiredSteps, fn($step) => $step['completed']));
            $optionalCompleted = count(array_filter($optionalSteps, fn($step) => $step['completed']));
            $totalCompleted = $requiredCompleted + $optionalCompleted;
            $totalSteps = count($requiredSteps) + count($optionalSteps);

            $phoneVerified = $seller->phone_verified_at !== null;
            $kycApproved = ($seller->kyc_status === 'approved' || $seller->kyc_verified_at !== null);

            return $this->respondWithSuccess('Onboarding progress retrieved', 200, [
                'can_complete' => $canComplete,
                'onboarding_completed' => $seller->onboarding_completed_at !== null,
                'is_verified' => (bool) $seller->is_verified,
                'phone_verified' => $phoneVerified,
                'kyc_approved' => $kycApproved,
                'payout_eligible' => $phoneVerified && $kycApproved,
                'required_steps' => $requiredSteps,
                'optional_steps' => $optionalSteps,
                'missing_required_steps' => $missingRequiredSteps,
                'completed_steps' => $completedSteps,
                'completion_summary' => [
                    'required_completed' => $requiredCompleted,
                    'required_total' => count($requiredSteps),
                    'optional_completed' => $optionalCompleted,
                    'optional_total' => count($optionalSteps),
                    'total_completed' => $totalCompleted,
                    'total_steps' => $totalSteps,
                    'completion_percentage' => round(($totalCompleted / $totalSteps) * 100)
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Progress retrieval error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id()
            ]);

            return $this->respondWithError('Error retrieving progress: ' . $e->getMessage(), 500);
        }
    }



    public function show(Seller $seller)
    {
        try {
            // Check if user has permission to view this seller
            $user = auth()->user();
            if (!$user->hasPermission('kyc.review') && $user->id !== $seller->user_id) {
                return $this->respondWithError('Unauthorized access', 403);
            }

            // Load relationships
            $seller->load(['user:id,email', 'category:id,name,slug']);

            return $this->respondWithSuccess('Seller profile retrieved', 200, $seller);

        } catch (\Exception $e) {
            return $this->respondWithError($e->getMessage(), 500);
        }
    }

    public function downloadDocument(Request $request, Seller $seller)
    {
        try {
            // Check if user has permission to download document
            $user = auth()->user();
            if (!$user->hasPermission('kyc.review') && $user->id !== $seller->user_id) {
                return $this->respondWithError('Unauthorized access', 403);
            }

            $documents = is_array($seller->id_documents) && !empty($seller->id_documents)
                ? array_values($seller->id_documents)
                : ($seller->id_document ? [$seller->id_document] : []);

            $index = max(0, (int) $request->query('index', 0));
            $selectedDoc = $documents[$index] ?? null;

            // Check if document exists
            if (!$selectedDoc) {
                return $this->respondWithError('No document found', 404);
            }

            // Identity documents are stored on the private disk; tolerate legacy /storage/ paths
            $path = ltrim(str_replace('/storage/', '', $selectedDoc), '/');

            if (!Storage::disk('local')->exists($path)) {
                return $this->respondWithError('Document file not found', 404);
            }

            // Get file mime type from the private disk
            $mimeType = Storage::disk('local')->mimeType($path) ?: 'application/octet-stream';

            // Generate a clean filename for download
            $filename = sprintf(
                '%s_ID_%s.%s',
                Str::slug($seller->business_name),
                $seller->id_type ?? 'document',
                pathinfo($path, PATHINFO_EXTENSION)
            );

            // Return file download response from the private disk
            return Storage::disk('local')->download(
                $path,
                $filename,
                ['Content-Type' => $mimeType]
            );

        } catch (\Exception $e) {
            return $this->respondWithError($e->getMessage(), 500);
        }
    }

    /**
     * Get or create a seller record for a user
     *
     * @param int $userId
     * @return Seller
     */
    protected function getOrCreateSeller(int $userId): Seller
    {
        $seller = Seller::where('user_id', $userId)->first();

        if (!$seller) {
            $seller = Seller::create([
                'user_id' => $userId,
                'business_name' => '',
                'business_address' => '',
                'phone_number' => '',
                'id_type' => null
            ]);
        }

        return $seller;
    }

    /**
     * Check if all required onboarding steps are completed
     *
     * @param Seller $seller
     * @param \App\Models\User $user
     * @return bool
     */
    protected function areRequiredStepsCompleted(Seller $seller, $user): bool
    {
        return $user->email_verified_at &&
               $seller->profile_completed_at &&
               ($seller->business_category_id || $seller->business_category) &&
               $seller->agreement_completed_at;
    }

    /**
     * Check if seller can complete onboarding
     * Only required steps need to be completed
     *
     * @param Seller $seller
     * @param \App\Models\User $user
     * @return bool
     */
    protected function canCompleteOnboarding(Seller $seller, $user): bool
    {
        return $this->areRequiredStepsCompleted($seller, $user);
    }

    /**
     * Get completed steps
     *
     * @param Seller $seller
     * @param \App\Models\User $user
     * @return array
     */
    protected function getCompletedSteps(Seller $seller, $user): array
    {
        $completedSteps = [];

        if ($user->email_verified_at) $completedSteps[] = 'email_verification';
        if ($seller->phone_verified_at) $completedSteps[] = 'phone_verification';
        if ($seller->profile_completed_at) $completedSteps[] = 'profile_completion';
        if ($seller->kyc_status === 'approved' || $seller->kyc_verified_at) $completedSteps[] = 'kyc_verification';
        if ($seller->agreement_completed_at) $completedSteps[] = 'agreement_acceptance';
        if ($seller->payment_info_completed_at) $completedSteps[] = 'payment_information';
        if ($seller->social_media_completed_at) $completedSteps[] = 'social_media';

        return $completedSteps;
    }

    /**
     * Get next steps to complete
     *
     * @param Seller $seller
     * @param \App\Models\User $user
     * @return array
     */
    protected function getNextSteps(Seller $seller, $user): array
    {
        $nextSteps = [];

        if (!$user->email_verified_at) $nextSteps[] = 'email_verification';
        if (!$seller->phone_verified_at) $nextSteps[] = 'phone_verification';
        if (!$seller->profile_completed_at || (!$seller->business_category_id && !$seller->business_category)) $nextSteps[] = 'profile_completion';
        if ($seller->kyc_status !== 'approved' && !$seller->kyc_verified_at) $nextSteps[] = 'kyc_verification';
        if (!$seller->agreement_completed_at) $nextSteps[] = 'agreement_acceptance';
        if (!$seller->payment_info_completed_at) $nextSteps[] = 'payment_information';
        if (!$seller->social_media_completed_at) $nextSteps[] = 'social_media';

        return $nextSteps;
    }

    /**
     * Update seller's social media information
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateSocialMedia(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'instagram_handle' => 'nullable|string|max:255',
                'facebook_page' => 'nullable|url|max:255',
                'twitter_handle' => 'nullable|string|max:255',
                'linkedin_page' => 'nullable|url|max:255',
                'tiktok_handle' => 'nullable|string|max:255',
                'youtube_channel' => 'nullable|url|max:255',
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Get or create seller record
            $seller = $this->getOrCreateSeller(auth()->id());

            // Update social media information
            $seller->instagram_handle = $request->instagram_handle;
            $seller->facebook_page = $request->facebook_page;
            $seller->twitter_handle = $request->twitter_handle;
            $seller->linkedin_page = $request->linkedin_page;
            $seller->tiktok_handle = $request->tiktok_handle;
            $seller->youtube_channel = $request->youtube_channel;

            // Mark social media as completed
            $seller->social_media_completed_at = now();
            $seller->save();

            return $this->respondWithSuccess('Social media information updated successfully', 200, [
                'seller' => $seller,
                'social_media_completed_at' => $seller->social_media_completed_at
            ]);

        } catch (\Exception $e) {
            Log::error('Social media update error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id()
            ]);

            return $this->respondWithError('Error updating social media: ' . $e->getMessage(), 500);
        }
    }

    // ===== ADMIN KYC REVIEW =====

    /**
     * List sellers with pending KYC submissions.
     * Admin only. GET /api/admin/kyc/pending
     */
    public function kycPending(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));

        $sellers = Seller::where('kyc_status', 'pending')
            ->with('user:id,username,email')
            ->orderBy('updated_at', 'asc') // oldest submission first
            ->paginate($perPage);

        $sellers->getCollection()->each->makeHidden([
            'id_number',
            'bank_account_number',
            'bank_routing_number',
            'paypal_email',
            'agreement_ip_address',
        ]);

        return $this->respondWithSuccess('Pending KYC submissions retrieved', 200, [
            'sellers' => $sellers->items(),
            'pagination' => [
                'current_page'   => $sellers->currentPage(),
                'last_page'      => $sellers->lastPage(),
                'per_page'       => $sellers->perPage(),
                'total'          => $sellers->total(),
                'has_more_pages' => $sellers->hasMorePages(),
            ],
        ]);
    }

    /**
     * Approve a seller's KYC submission.
     * Admin only. POST /api/admin/kyc/{seller}/approve
     */
    public function kycApprove(Seller $seller)
    {
        if ($seller->kyc_status !== 'pending') {
            return $this->respondWithError(
                "Cannot approve: KYC status is '{$seller->kyc_status}', expected 'pending'.",
                422
            );
        }

        $seller->update([
            'kyc_status'           => 'approved',
            'kyc_verified_at'      => now(),
            'kyc_rejection_reason' => null,
            'is_verified'          => true,
        ]);

        Log::info('KYC approved', ['seller_id' => $seller->id, 'admin_id' => auth()->id()]);

        return $this->respondWithSuccess('KYC approved successfully', 200, [
            'seller_id'       => $seller->id,
            'kyc_status'      => $seller->kyc_status,
            'kyc_verified_at' => $seller->kyc_verified_at,
        ]);
    }

    /**
     * Reject a seller's KYC submission.
     * Admin only. POST /api/admin/kyc/{seller}/reject
     */
    public function kycReject(Request $request, Seller $seller)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->respondWithValidationError($validator->errors(), 422);
        }

        if ($seller->kyc_status !== 'pending') {
            return $this->respondWithError(
                "Cannot reject: KYC status is '{$seller->kyc_status}', expected 'pending'.",
                422
            );
        }

        $seller->update([
            'kyc_status'           => 'rejected',
            'kyc_verified_at'      => null,
            'kyc_rejection_reason' => $request->input('reason'),
        ]);

        Log::info('KYC rejected', [
            'seller_id' => $seller->id,
            'admin_id'  => auth()->id(),
            'reason'    => $request->input('reason'),
        ]);

        return $this->respondWithSuccess('KYC rejected', 200, [
            'seller_id'            => $seller->id,
            'kyc_status'           => $seller->kyc_status,
            'kyc_rejection_reason' => $seller->kyc_rejection_reason,
        ]);
    }
}
