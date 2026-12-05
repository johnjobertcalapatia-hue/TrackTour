import { post } from '@/shared/services/api'

export type RegistrableRole = 'tourist' | 'business_owner' | 'rider'

export interface RegistrationCodeSent {
  email: string
  /** Seconds until another code may be requested. */
  retry_after: number
  expires_in_minutes: number
}

/**
 * Every sign-up proves the email first: the server emails a 6-digit code and
 * /register creates the account only with that code. Nothing is saved here.
 */
export function sendRegistrationCode(email: string, role: RegistrableRole, mobileNumber?: string) {
  return post<RegistrationCodeSent>('/auth/registration-code', {
    email: email.trim().toLowerCase(),
    role,
    // Optional: the server then refuses a number that is already registered
    // before sending anything, so the form can show it under the field.
    ...(mobileNumber ? { mobile_number: mobileNumber } : {}),
  })
}

/** Checks the code without using it up; /register consumes it. */
export function verifyRegistrationCode(email: string, otpCode: string) {
  return post<null>('/auth/registration-code/verify', { email: email.trim().toLowerCase(), otp_code: otpCode })
}

export interface MobileCodeSent {
  /** Masked, e.g. 0917•••4567. */
  mobile_number: string
  retry_after: number
  expires_in_minutes: number
}

/**
 * Stage 9: text a code to the mobile number. The server sends it only after
 * checking the email code (without using it up), so pass that code along.
 */
export function sendMobileCode(params: { role: RegistrableRole; email: string; emailCode: string; mobileNumber: string }) {
  return post<MobileCodeSent>('/auth/registration-mobile-code', {
    role: params.role,
    email: params.email.trim().toLowerCase(),
    otp_code: params.emailCode,
    mobile_number: params.mobileNumber,
  })
}

/** Checks the SMS code without using it up; /register consumes it. */
export function verifyMobileCode(mobileNumber: string, code: string) {
  return post<null>('/auth/registration-mobile-code/verify', { mobile_number: mobileNumber, mobile_otp_code: code })
}

export interface ApiErrorShape {
  status?: number
  message?: string
  errors?: Record<string, string[]>
  retryAfter?: number
}

/** Pull the useful parts out of an axios error from the auth endpoints. */
export function readApiError(err: unknown): ApiErrorShape {
  const response = (err as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]>; retry_after?: number } }
  }).response
  return {
    status: response?.status,
    message: response?.data?.message,
    errors: response?.data?.errors,
    retryAfter: response?.data?.retry_after,
  }
}
