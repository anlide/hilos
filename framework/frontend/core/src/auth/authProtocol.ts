// The wire vocabulary of the sign-in surface: every client→server command an auth
// flow can send, declared once for all three view frameworks (HIL-409). The names
// are byte-equal to their PHP counterparts in `HilosSignalConstants`, and each
// constant names the one it mirrors.
//
// Names only, no behavior and no imports: the modules that drive these commands
// read them from here, and so does a project that sends one itself. Which of them
// a deployment can actually reach is not decided here either — that is the method
// registry the project composes and the handlers its backend mounts.

/** Client→server: look an identifier up while it is typed (PHP `HilosSignalConstants::HILOS_DETECT_IDENTIFIER`). */
export const AUTH_ACTION_DETECT_IDENTIFIER = 'hilos_detect_identifier'
export const AUTH_ACTION_LEGAL_CONSENT = 'hilos_legal_consent'

/** Client→server: email+password login (PHP `HilosSignalConstants::HILOS_LOGIN`). */
export const AUTH_ACTION_LOGIN = 'hilos_login'

/** Client→server: email+password registration (PHP `HilosSignalConstants::HILOS_REGISTER`). */
export const AUTH_ACTION_REGISTER = 'hilos_register'

/** Client→server: submit the confirmation code that creates the reserved account (PHP `HilosSignalConstants::HILOS_CONFIRM_REGISTER`). */
export const AUTH_ACTION_CONFIRM_REGISTER = 'hilos_confirm_register'

/** Client→server: re-send a pending registration's confirmation code (PHP `HilosSignalConstants::HILOS_REQUEST_REGISTER_CONFIRM`). */
export const AUTH_ACTION_REQUEST_REGISTER_CONFIRM =
  'hilos_request_register_confirm'

/** Client→server: ask for a password-reset code (PHP `HilosSignalConstants::HILOS_REQUEST_PASSWORD_RESET`). */
export const AUTH_ACTION_REQUEST_PASSWORD_RESET = 'hilos_request_password_reset'

/** Client→server: submit a password-reset code, without the new password (PHP `HilosSignalConstants::HILOS_CONFIRM_PASSWORD_RESET`). */
export const AUTH_ACTION_CONFIRM_PASSWORD_RESET = 'hilos_confirm_password_reset'

/** Client→server: save the new password of an accepted recovery (PHP `HilosSignalConstants::HILOS_COMPLETE_PASSWORD_RESET`). */
export const AUTH_ACTION_COMPLETE_PASSWORD_RESET =
  'hilos_complete_password_reset'

/** Client→server: save the first password of a proved registration, which creates the account (PHP `HilosSignalConstants::HILOS_COMPLETE_REGISTRATION`). */
export const AUTH_ACTION_COMPLETE_REGISTRATION = 'hilos_complete_registration'

/** Client→server: create the account of a proved registration with no password at all (PHP `HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSWORDLESS`). */
export const AUTH_ACTION_COMPLETE_REGISTRATION_PASSWORDLESS =
  'hilos_complete_registration_passwordless'

/** Client→server: create an account on the passkey the device just made (PHP `HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSKEY`, HIL-1104). */
export const AUTH_ACTION_COMPLETE_REGISTRATION_PASSKEY =
  'hilos_complete_registration_passkey'

/** Client→server: send a one-time login code to a phone over a chosen channel (PHP `HilosSignalConstants::HILOS_REQUEST_PHONE_CODE`). */
export const AUTH_ACTION_REQUEST_PHONE_CODE = 'hilos_request_phone_code'

/** Client→server: submit a one-time login code for a phone (PHP `HilosSignalConstants::HILOS_CONFIRM_PHONE_CODE`). */
export const AUTH_ACTION_CONFIRM_PHONE_CODE = 'hilos_confirm_phone_code'

/** Client→server: request an email magic-link sign-in token (PHP `HilosSignalConstants::HILOS_REQUEST_MAGIC_LINK`). */
export const AUTH_ACTION_REQUEST_MAGIC_LINK = 'hilos_request_magic_link'

/** Client→server: submit an email magic-link sign-in token (PHP `HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK`). */
export const AUTH_ACTION_CONFIRM_MAGIC_LINK = 'hilos_confirm_magic_link'

/** Client→server: submit the code that rode in the magic-link letter (PHP `HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK_CODE`). */
export const AUTH_ACTION_CONFIRM_MAGIC_LINK_CODE =
  'hilos_confirm_magic_link_code'

/** Client→server: leave the code screen and free what this session held (PHP `HilosSignalConstants::HILOS_CANCEL_REGISTRATION`). */
export const AUTH_ACTION_CANCEL_REGISTRATION = 'hilos_cancel_registration'

/** Client→server: begin an OAuth login by minting the provider authorize URL (PHP `HilosSignalConstants::HILOS_OAUTH_START`). */
export const AUTH_ACTION_OAUTH_START = 'hilos_oauth_start'

/** Client→server: hand back the OAuth provider code+state after the redirect (PHP `HilosSignalConstants::HILOS_OAUTH_CALLBACK`). */
export const AUTH_ACTION_OAUTH_CALLBACK = 'hilos_oauth_callback'

/** Client→server: read the return target of a signed attempt (PHP `HilosSignalConstants::HILOS_OAUTH_RETURN_TARGET`). */
export const AUTH_ACTION_OAUTH_RETURN_TARGET = 'hilos_oauth_return_target'

/** Client→server: this new connection is the tab whose OAuth trip runs under this key (PHP `HilosSignalConstants::HILOS_OAUTH_RESUME`). */
export const AUTH_ACTION_OAUTH_RESUME = 'hilos_oauth_resume'

/** Client→server: clear the success announcement an auth flow left on this session (PHP `HilosSignalConstants::HILOS_DISMISS_SESSION_ACK`). */
export const AUTH_ACTION_DISMISS_SESSION_ACK = 'hilos_dismiss_session_ack'

/** Client→server: mint usernameless (discoverable) login-ceremony options (PHP `HilosSignalConstants::HILOS_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS`). */
export const AUTH_ACTION_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS =
  'hilos_passkey_discoverable_login_options'

/** Client→server: verify a WebAuthn login assertion (PHP `HilosSignalConstants::HILOS_PASSKEY_LOGIN_CONFIRM`). */
export const AUTH_ACTION_PASSKEY_LOGIN_CONFIRM = 'hilos_passkey_login_confirm'

/** Client→server: mint register-ceremony options for the signed-in user (PHP `HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS`). */
export const AUTH_ACTION_PASSKEY_REGISTER_OPTIONS =
  'hilos_passkey_register_options'

/** Client→server: mint creation options of a passkey that starts a new account, or refuse (PHP `HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS`, HIL-1104). */
export const AUTH_ACTION_REGISTRATION_PASSKEY_OPTIONS =
  'hilos_registration_passkey_options'

/** Client→server: verify a WebAuthn register attestation (PHP `HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM`). */
export const AUTH_ACTION_PASSKEY_REGISTER_CONFIRM =
  'hilos_passkey_register_confirm'

/** Client→server: begin linking an OAuth provider to the signed-in account (PHP `HilosSignalConstants::HILOS_LINK_OAUTH_START`). */
export const AUTH_ACTION_LINK_OAUTH_START = 'hilos_link_oauth_start'

/** Client→server: redeem an OAuth link token after re-auth (PHP `HilosSignalConstants::HILOS_LINK_OAUTH_AFTER_REAUTH`). */
export const AUTH_ACTION_LINK_OAUTH_AFTER_REAUTH =
  'hilos_link_oauth_after_reauth'

/** Client→server: create a provider account after consent (PHP `HilosSignalConstants::HILOS_OAUTH_CREATE_ACCOUNT`, HIL-1235). */
export const AUTH_ACTION_OAUTH_CREATE_ACCOUNT = 'hilos_oauth_create_account'

/** Client→server: the code of a sign-in held on its second factor (PHP `HilosSignalConstants::HILOS_CONFIRM_SECOND_FACTOR`). */
export const AUTH_ACTION_CONFIRM_SECOND_FACTOR = 'hilos_confirm_second_factor'

/** Client→server: let a sign-in held on its second factor go (PHP `HilosSignalConstants::HILOS_CANCEL_SECOND_FACTOR`). */
export const AUTH_ACTION_CANCEL_SECOND_FACTOR = 'hilos_cancel_second_factor'

/** Client→server: open the enrolment an administrator requires on the way in (PHP `HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_START`). */
export const AUTH_ACTION_SECOND_FACTOR_SETUP_START =
  'hilos_second_factor_setup_start'

/** Client→server: confirm that enrolment with its first code (PHP `HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_CONFIRM`). */
export const AUTH_ACTION_SECOND_FACTOR_SETUP_CONFIRM =
  'hilos_second_factor_setup_confirm'

/** Client→server: go in after the backup codes of that enrolment (PHP `HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_FINISH`). */
export const AUTH_ACTION_SECOND_FACTOR_SETUP_FINISH =
  'hilos_second_factor_setup_finish'

/** Client→server: ask the delayed removal of the second factor from the code step (PHP `HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_REQUEST`). */
export const AUTH_ACTION_SECOND_FACTOR_RESET_REQUEST =
  'hilos_second_factor_reset_request'

/** Client→server: cancel a removal by the "it was not me" link, signed in or not (PHP `HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK`). */
export const AUTH_ACTION_SECOND_FACTOR_RESET_CANCEL_LINK =
  'hilos_second_factor_reset_cancel_link'
