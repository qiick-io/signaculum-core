# Set up two-factor authentication

1. In **Settings → Security**, choose **Enable 2FA**.
2. Confirm your identity using one of the methods offered.
3. Scan the QR code or enter the setup key in your authenticator app, then choose **Continue**.
4. Enter the six-digit code from your authenticator app and choose **Confirm**.

Closing or cancelling clears the setup details from the page. If the five-minute confirmation window expires or another tab clears the pending setup, choose **Enable 2FA** again and confirm your identity.

## Replace an authenticator app

A confirmed authenticator app is never replaced in place. A confirmed request to `POST /user/two-factor-authentication` with `force=true` starts a replacement in that browser session. The QR code and setup key endpoints then return the new seed. The current app keeps working, at sign-in and for identity confirmation, until `POST /user/confirmed-two-factor-authentication` receives a valid code from the new app within the five-minute confirmation window. If the window expires, start again.

Once the new code is verified:

- the old app stops working, and Signaculum forgets the pending seed;
- every other browser session of the account is signed out, and the browser that verified the new app stays signed in;
- the account's OIDC access tokens, refresh tokens and authorization codes are revoked, as after a password change;
- the activity log records `two_factor_replaced`, and the account owner gets a security notice;
- the code used to verify the new app cannot also confirm a later sensitive action;
- recovery codes stay the same.
