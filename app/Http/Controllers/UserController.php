<?php

namespace App\Http\Controllers;
use App\Models\User;
use App\Http\Controllers\ImprovedController;
use App\Http\Resources\UserAccountResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use App\Traits\ReferenceGeneratorTrait;
use Illuminate\Support\Facades\Log;
use App\Models\Role;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\RateLimiter;
use App\Services\FileService;
use App\Services\EmailService;


class UserController extends ImprovedController
{
    use ReferenceGeneratorTrait;
    protected $fileService;
    protected $emailService;

    public function __construct(FileService $fileService, EmailService $emailService)
    {
        $this->fileService = $fileService;
        $this->emailService = $emailService;
    }

    public function register(Request $request)
    {
        try {
            $validator = $this->validateUserInfo();
            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Validate password
            $passwordErrors = $this->validatePassword($request->password);
            if (!empty($passwordErrors)) {
                return $this->respondWithValidationError(['password' => $passwordErrors], 422);
            }

            DB::beginTransaction();
            $userData = [
                'email' => $request->email,
                'username' => $request->username,
                'password' => Hash::make($request->password),
            ];
            if ($request->has('phone_number')) {
                $userData['phone_number'] = $request->phone_number;
            }
            $user = User::create($userData);
            $defaultRole = Role::where('slug', 'customer')->first();
            if ($defaultRole) {
                $user->roles()->attach($defaultRole->id);
            }
            $tokenData = $this->emailService->generateVerificationToken($user);
            $emailSent = $this->emailService->sendVerificationEmail(
                $user,
                $tokenData['verification_url'],
                $tokenData['verification_code']
            );
            DB::commit();
            request()->session()->regenerate();
            // Keep newly registered users logged in for a normal session without persistent remember-me
            Auth::guard('web')->login($user, false);
            $response = $this->respondWithSuccess("Account Created Successfully", 200, [
                'user' => new UserAccountResource($user),
                'email_verification_required' => true,
                'verification_email_sent' => $emailSent
            ]);
            return $response;
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->respondWithError($e->getMessage(), 500);
        }
    }

    public function login(Request $request)
    {
        try {
            $validator = $this->validateLoginCredentials();
            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            $throttleKey = Str::lower($request->email) . '|' . $request->ip();
            if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
                $seconds = RateLimiter::availableIn($throttleKey);
                return $this->respondWithError(
                    "Too many login attempts. Please try again in {$seconds} seconds.",
                    429
                );
            }

            $credentials = $request->only('email', 'password');
            $user = User::where('email', $credentials['email'])->first();

            if (!$user || !Hash::check($credentials['password'], $user->password)) {
                RateLimiter::hit($throttleKey, 60);
                return $this->respondWithError("Invalid credentials", 401);
            }

            if (!$user->isActive()) {
                return $this->respondWithError("This account has been deactivated.", 403);
            }

            RateLimiter::clear($throttleKey);

            // Mandatory 2FA for privileged accounts (superadmin, admin, staff)
            if ($user->isPrivileged() && !$user->two_factor_enabled) {
                $recoveryCodes = [];
                for ($i = 0; $i < 8; $i++) {
                    $recoveryCodes[] = strtoupper(Str::random(10));
                }
                $user->two_factor_enabled = true;
                $user->two_factor_recovery_codes = json_encode($recoveryCodes);
                $user->save();
            }

            // Check if 2FA is enabled
            if ($user->two_factor_enabled) {
                // Generate and send 2FA code
                $result = $this->emailService->generateAndSendTwoFactorCode($user);
                
                if (!$result['success']) {
                    return $this->respondWithError('Failed to send two-factor code', 500);
                }

                $challengeToken = Str::random(64);
                \Illuminate\Support\Facades\Cache::put("2fa_challenge_{$challengeToken}", [
                    'user_id' => $user->id,
                    'remember_me' => (bool) $request->remember_me,
                ], now()->addMinutes(10));

                // Return partial success - user needs to verify 2FA
                return $this->respondWithSuccess('Two-factor code sent to your email', 200, [
                    'requires_2fa' => true,
                    'user_id' => $user->id,
                    'challenge_token' => $challengeToken,
                    'expires_at' => $result['expires_at']
                ]);
            }
            
            $minutes = $request->remember_me ? 60 * 24 * 30 : 60 * 24;
            config(['session.lifetime' => $minutes]);
            $request->session()->regenerate();
            // Persistent login: only if remember_me is true
            Auth::guard('web')->login($user, $request->remember_me ? true : false);
            
            return $this->respondWithSuccess("Login successful", 200, [
                'user' => new UserAccountResource($user)
            ]);
        } catch (\Exception $e) {
            return $this->respondWithError($e->getMessage(), 500);
        }
    }

    public function uploadProfilePicture(Request $request)
    {
        try {
            $user = auth()->user();

            // Log the request for debugging
            Log::info('Profile picture upload request', [
                'content_type' => $request->header('Content-Type'),
                'has_file' => $request->hasFile('profile_picture')
            ]);

            // Validate the request
            $validator = Validator::make($request->all(), [
                'profile_picture' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Use the FileService to upload the profile picture
            $filePath = $this->fileService->uploadFile(
                $request->file('profile_picture'),
                'profile-pictures'
            );

            if (!$filePath) {
                return $this->respondWithError('Failed to upload profile picture', 500);
            }

            // Delete old profile picture if it exists
            if ($user->profile_picture) {
                $this->fileService->deleteFile($user->profile_picture);
                Log::info('Deleted old profile picture', [
                    'user_id' => $user->id,
                    'old_path' => $user->profile_picture
                ]);
            }

            // Update the profile with the new image path
            $user->update([
                'profile_picture' => $filePath
            ]);

            return $this->respondWithSuccess('Profile picture uploaded successfully', 200, [
                'profile_picture' => $filePath
            ]);

        } catch (\Exception $e) {
            Log::error('Error uploading profile picture', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error uploading profile picture: ' . $e->getMessage(), 500);
        }
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        
        return $this->respondWithSuccess("Logged out successfully", 200);
    }

    public function validateUserInfo()
    {
        return Validator::make(request()->all(), [
            'email' => 'required|email|unique:users,email',
            'username' => 'required|unique:users',
            'password' => 'required|min:8',
            'phone_number' => 'nullable|string|max:20'
        ]);
    }

    protected function validateLoginCredentials()
    {
        return Validator::make(request()->all(), [
            'email' => ['required', 'email'],
            'password' => ['required'],
            'remember_me' => ['sometimes', 'boolean']
        ]);
    }

    /**
     * Update user profile information
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateProfile(Request $request)
    {
        try {
            $user = auth()->user();

            // Validate the request
            $validator = Validator::make($request->all(), [
                'username' => 'sometimes|required|string|max:255|unique:users,username,' . $user->id,
                'phone_number' => 'nullable|string|max:20',
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Update user data
            $userData = [];

            if ($request->has('username')) {
                $userData['username'] = $request->username;
            }

            if ($request->has('phone_number')) {
                $userData['phone_number'] = $request->phone_number;
            }

            if (!empty($userData)) {
                $user->update($userData);
            }

            return $this->respondWithSuccess('Profile updated successfully', 200, [
                'user' => new UserAccountResource($user)
            ]);

        } catch (\Exception $e) {
            Log::error('Error updating profile', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error updating profile: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get user profile information
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getProfile()
    {
        try {
            $user = auth()->user();

            return $this->respondWithSuccess('Profile retrieved successfully', 200, [
                'user' => new UserAccountResource($user)
            ]);

        } catch (\Exception $e) {
            Log::error('Error retrieving profile', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error retrieving profile: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get user roles
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getRoles()
    {
        try {
            $user = auth()->user();
            $roles = $user->roles()->get(['roles.id', 'roles.name', 'roles.slug'])->makeHidden(['pivot']);

            return $this->respondWithSuccess('User roles retrieved successfully', 200, [
                'roles' => $roles
            ]);

        } catch (\Exception $e) {
            Log::error('Error retrieving user roles', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error retrieving user roles: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Resend verification email
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function resendVerificationEmail(Request $request)
    {
        try {
            $user = auth()->user();

            // Check if email is already verified
            if ($user->email_verified_at) {
                return $this->respondWithError('Email is already verified. No need to resend verification.', 400);
            }

            // Generate new token and send email
            $result = $this->emailService->resendVerificationEmail($user);

            if (!$result['success']) {
                return $this->respondWithError($result['message'], 500);
            }

            return $this->respondWithSuccess('Verification email sent successfully', 200, [
                'verification_email_sent' => true,
            ]);
        } catch (\Exception $e) {
            Log::error('Error resending verification email', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error resending verification email: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Verify email with token
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function verifyEmailToken(Request $request)
    {
        try {
            // Get token from request parameters or route parameter
            $token = $request->token ?? $request->route('token');

            if (!$token) {
                return $this->respondWithValidationError(['token' => ['Verification token is required']], 400);
            }

            // Verify the token
            $result = $this->emailService->verifyToken($token);

            if (!$result['success']) {
                return $this->respondWithError($result['message'], 400);
            }

            // Get the verified user from the result
            $user = $result['user'];

            return $this->respondWithSuccess('Email verified successfully', 200, [
                'user' => new UserAccountResource($user),
                'email_verified' => true
            ]);
        } catch (\Exception $e) {
            Log::error('Email token verification error', [
                'error' => $e->getMessage(),
                'token' => $request->token ?? $request->route('token') ?? null
            ]);

            return $this->respondWithError('Error verifying email token: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Check email verification status
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function checkEmailVerification()
    {
        try {
            $user = auth()->user();

            return $this->respondWithSuccess('Email verification status retrieved', 200, [
                'email_verified' => $user->email_verified_at !== null,
                'email' => $user->email
            ]);
        } catch (\Exception $e) {
            Log::error('Error checking email verification status', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage()
            ]);

            return $this->respondWithError('Error checking email verification status: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Verify email with verification code
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function verifyEmailCode(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'code' => 'required|string|size:6'
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Verify the code without requiring email
            $result = $this->emailService->verifyCodeOnly($request->code);

            if (!$result['success']) {
                return $this->respondWithError($result['message'], 400);
            }

            // Get the verified user from the result
            $user = $result['user'];

            return $this->respondWithSuccess('Email verified successfully', 200, [
                'user' => new UserAccountResource($user),
                'email_verified' => true
            ]);
        } catch (\Exception $e) {
            Log::error('Email code verification error', [
                'error' => $e->getMessage(),
                'code' => $request->code ?? null
            ]);

            return $this->respondWithError('Error verifying email code: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Send password reset email
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function forgotPassword(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email'
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Find the user by email
            $user = User::where('email', $request->email)->first();

            if (!$user) {
                // For security reasons, don't reveal if email exists or not
                return $this->respondWithSuccess('If an account with that email exists, a password reset link has been sent.', 200);
            }

            // Generate password reset token and send email
            $tokenData = $this->emailService->generatePasswordResetToken($user);
            $emailSent = $this->emailService->sendPasswordResetEmail(
                $user,
                $tokenData['reset_url'],
                $tokenData['reset_code']
            );

            if (!$emailSent) {
                return $this->respondWithError('Failed to send password reset email', 500);
            }

            return $this->respondWithSuccess('If an account with that email exists, a password reset link has been sent.', 200, [
                'reset_email_sent' => true,
            ]);

        } catch (\Exception $e) {
            Log::error('Error sending password reset email', [
                'email' => $request->email,
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error sending password reset email: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Reset password using token
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function resetPasswordWithToken(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'token' => 'required|string',
                'password' => 'required|string|min:8|confirmed'
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Reset the password using the token
            $result = $this->emailService->resetPasswordWithToken(
                $request->token,
                $request->password
            );

            if (!$result['success']) {
                return $this->respondWithError($result['message'], 400);
            }

            return $this->respondWithSuccess('Password reset successfully', 200, [
                'password_reset' => true
            ]);

        } catch (\Exception $e) {
            Log::error('Error resetting password with token', [
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error resetting password: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Reset password using reset code
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function resetPasswordWithCode(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'code' => 'required|string|size:6',
                'password' => 'required|string|min:8|confirmed'
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Reset the password using the code
            $result = $this->emailService->resetPasswordWithCode(
                $request->code,
                $request->password
            );

            if (!$result['success']) {
                return $this->respondWithError($result['message'], 400);
            }

            return $this->respondWithSuccess('Password reset successfully', 200, [
                'password_reset' => true
            ]);

        } catch (\Exception $e) {
            Log::error('Error resetting password with code', [
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error resetting password: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Verify password reset token (without resetting password)
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function verifyResetToken(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'token' => 'required|string'
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Verify the token
            $result = $this->emailService->verifyPasswordResetToken($request->token);

            if (!$result['success']) {
                return $this->respondWithError($result['message'], 400);
            }

            return $this->respondWithSuccess('Valid reset token', 200, [
                'token_valid' => true,
                'email' => $result['email']
            ]);

        } catch (\Exception $e) {
            Log::error('Error verifying reset token', [
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error verifying reset token: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Verify password reset code (without resetting password)
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function verifyResetCode(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'code' => 'required|string|size:6'
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            // Verify the code
            $result = $this->emailService->verifyPasswordResetCode($request->code);

            if (!$result['success']) {
                return $this->respondWithError($result['message'], 400);
            }

            return $this->respondWithSuccess('Valid reset code', 200, [
                'code_valid' => true,
                'email' => $result['email']
            ]);

        } catch (\Exception $e) {
            Log::error('Error verifying reset code', [
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error verifying reset code: ' . $e->getMessage(), 500);
        }
    }

    private function validatePassword($password)
    {
        $errors = [];
        if (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters long.';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Password must contain at least one uppercase letter.';
        }
        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = 'Password must contain at least one lowercase letter.';
        }
        if (!preg_match('/[0-9]/', $password)) {
            $errors[] = 'Password must contain at least one number.';
        }
        if (!preg_match('/[^A-Za-z0-9]/', $password)) {
            $errors[] = 'Password must contain at least one special character.';
        }
        return $errors;
    }

    /**
     * Allow users (verified or unverified) to update their email address
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateEmail(Request $request)
    {
        try {
            $user = auth()->user();

            // Require password re-entry
            $validator = Validator::make($request->all(), [
                'email' => 'required|email|unique:users,email',
                'password' => 'required|string',
            ]);
            if ($validator->fails()) {
                return $this->respondWithError('The given data was invalid', 422, $validator->errors());
            }

            if (!\Hash::check($request->password, $user->password)) {
                return $this->respondWithError('Incorrect password.', 401);
            }

            $newEmail = $request->email;
            if ($newEmail === $user->email) {
                return $this->respondWithError('New email is the same as the current email.', 400);
            }

            // Check if the new email is already registered and verified
            $existingUser = \App\Models\User::where('email', $newEmail)->first();
            if ($existingUser) {
                if ($existingUser->email_verified_at) {
                    return $this->respondWithError('Unable to update email.', 400);
                }
            }

            // Invalidate all previous verification tokens for this user
            \App\Models\EmailVerificationToken::where('user_id', $user->id)->delete();

            $wasVerified = (bool) $user->email_verified_at;
            $oldEmail = $user->getOriginal('email');

            // Update the user's email and reset verification
            $user->email = $newEmail;
            $user->email_verified_at = null;
            $user->save();

            // Generate and send a new verification email
            $tokenData = $this->emailService->generateVerificationToken($user, $newEmail);
            $emailSent = $this->emailService->sendVerificationEmail(
                $user,
                $tokenData['verification_url'],
                $tokenData['verification_code']
            );

            // If user was previously verified, notify old email
            if ($wasVerified && $oldEmail) {
                // Simulate notification to old email (real implementation would send an email)
                \Log::info('Notify old email of email change', [
                    'user_id' => $user->id,
                    'old_email' => $oldEmail,
                    'new_email' => $newEmail,
                ]);
            }

            // Log the change for audit
            \Log::info('User updated email', [
                'user_id' => $user->id,
                'old_email' => $oldEmail,
                'new_email' => $newEmail,
                'ip' => $request->ip(),
            ]);

            return $this->respondWithSuccess(
                'Email updated successfully. Please check your new email for a verification link.',
                200,
                [
                    'verification_email_sent' => $emailSent,
                    'email' => $newEmail
                ]
            );
        } catch (\Exception $e) {
            \Log::error('Error updating email', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage()
            ]);
            return $this->respondWithError('Error updating email: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Enable two-factor authentication for the user
     */
    public function enableTwoFactor(Request $request)
    {
        try {
            $user = auth()->user();
            
            if ($user->two_factor_enabled) {
                return $this->respondWithError('Two-factor authentication is already enabled', 400);
            }
            
            // Generate recovery codes
            $recoveryCodes = [];
            for ($i = 0; $i < 8; $i++) {
                $recoveryCodes[] = strtoupper(Str::random(10));
            }
            
            // Update user
            $user->two_factor_enabled = true;
            $user->two_factor_recovery_codes = json_encode($recoveryCodes);
            $user->save();
            
            return $this->respondWithSuccess('Two-factor authentication enabled successfully', 200, [
                'recovery_codes' => $recoveryCodes,
                'message' => 'Please save these recovery codes in a safe place. They can be used to access your account if you lose your device.'
            ]);
        } catch (\Exception $e) {
            return $this->respondWithError('Error enabling two-factor authentication: ' . $e->getMessage(), 500);
        }
    }
    
    /**
     * Disable two-factor authentication for the user
     */
    public function disableTwoFactor(Request $request)
    {
        try {
            $user = auth()->user();
            
            if ($user->isPrivileged()) {
                return $this->respondWithError('Two-factor authentication is mandatory for privileged accounts.', 403);
            }

            if (!$user->two_factor_enabled) {
                return $this->respondWithError('Two-factor authentication is not enabled', 400);
            }
            
            // Verify password before disabling
            $validator = Validator::make($request->all(), [
                'password' => 'required|string'
            ]);
            
            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }
            
            if (!Hash::check($request->password, $user->password)) {
                return $this->respondWithError('Invalid password', 401);
            }
            
            // Disable 2FA
            $user->two_factor_enabled = false;
            $user->two_factor_secret = null;
            $user->two_factor_recovery_codes = null;
            $user->save();
            
            return $this->respondWithSuccess('Two-factor authentication disabled successfully', 200);
        } catch (\Exception $e) {
            return $this->respondWithError('Error disabling two-factor authentication: ' . $e->getMessage(), 500);
        }
    }
    
    /**
     * Verify two-factor authentication code during login
     */
    public function verifyTwoFactorCode(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'code' => 'required|string|size:6'
            ]);
            
            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }
            
            $user = auth()->user();
            
            if (!$user) {
                return $this->respondWithError('User not authenticated', 401);
            }
            
            // Verify the code
            $result = $this->emailService->verifyTwoFactorCode($user, $request->code);
            
            if (!$result['success']) {
                return $this->respondWithError($result['message'], 400, [
                    'attempts_remaining' => $result['attempts_remaining'] ?? null
                ]);
            }
            
            return $this->respondWithSuccess('Two-factor authentication successful', 200, [
                'user' => new UserAccountResource($user)
            ]);
        } catch (\Exception $e) {
            return $this->respondWithError('Error verifying two-factor code: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Verify two-factor login challenge (unauthenticated pre-login step).
     * POST /api/2fa/challenge
     */
    public function verifyTwoFactorChallenge(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'challenge_token' => 'required|string',
                'code' => 'required|string',
            ]);

            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }

            $challengeKey = '2fa_challenge_' . $request->input('challenge_token');
            $challenge = \Illuminate\Support\Facades\Cache::get($challengeKey);

            if (!$challenge || empty($challenge['user_id'])) {
                return $this->respondWithError('Invalid or expired 2FA challenge.', 401);
            }

            $user = User::find($challenge['user_id']);
            if (!$user || !$user->two_factor_enabled) {
                return $this->respondWithError('Invalid 2FA challenge.', 401);
            }

            $code = trim((string) $request->input('code'));
            $verified = false;

            if (strlen($code) === 6 && ctype_digit($code)) {
                $result = $this->emailService->verifyTwoFactorCode($user, $code);
                if (!$result['success']) {
                    return $this->respondWithError($result['message'], 400, [
                        'attempts_remaining' => $result['attempts_remaining'] ?? null,
                    ]);
                }
                $verified = true;
            } else {
                // Allow single-use recovery code verification
                $recoveryCodes = json_decode($user->two_factor_recovery_codes ?? '[]', true) ?: [];
                $matchedIndex = array_search(strtoupper($code), $recoveryCodes, true);
                if ($matchedIndex !== false) {
                    unset($recoveryCodes[$matchedIndex]);
                    $user->two_factor_recovery_codes = json_encode(array_values($recoveryCodes));
                    $user->save();
                    $verified = true;
                }
            }

            if (!$verified) {
                return $this->respondWithError('Invalid 2FA or recovery code.', 400);
            }

            \Illuminate\Support\Facades\Cache::forget($challengeKey);

            $remember = !empty($challenge['remember_me']);
            $minutes = $remember ? 60 * 24 * 30 : 60 * 24;
            config(['session.lifetime' => $minutes]);
            $request->session()->regenerate();
            Auth::guard('web')->login($user, $remember);

            return $this->respondWithSuccess('Two-factor authentication successful', 200, [
                'user' => new UserAccountResource($user),
            ]);
        } catch (\Exception $e) {
            return $this->respondWithError('Error verifying two-factor challenge: ' . $e->getMessage(), 500);
        }
    }
    
    /**
     * Get recovery codes for the user
     */
    public function getRecoveryCodes(Request $request)
    {
        try {
            $user = auth()->user();
            
            if ($user->isPrivileged()) {
                return $this->respondWithError('Two-factor authentication is mandatory for privileged accounts.', 403);
            }

            if (!$user->two_factor_enabled) {
                return $this->respondWithError('Two-factor authentication is not enabled', 400);
            }
            
            // Verify password before showing recovery codes
            $validator = Validator::make($request->all(), [
                'password' => 'required|string'
            ]);
            
            if ($validator->fails()) {
                return $this->respondWithValidationError($validator->errors(), 422);
            }
            
            if (!Hash::check($request->password, $user->password)) {
                return $this->respondWithError('Invalid password', 401);
            }
            
            $recoveryCodes = json_decode($user->two_factor_recovery_codes, true) ?? [];
            
            return $this->respondWithSuccess('Recovery codes retrieved successfully', 200, [
                'recovery_codes' => $recoveryCodes
            ]);
        } catch (\Exception $e) {
            return $this->respondWithError('Error retrieving recovery codes: ' . $e->getMessage(), 500);
        }
    }


}

