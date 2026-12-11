import { Platform } from 'react-native';

/**
 * "Sign in with Google" on Android and iOS. Google gives the app an ID token for our Web OAuth client
 * (EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID, a public ID, not a secret), and the server checks it. Not offered on the web
 * build or when the client ID is not set.
 */
const WEB_CLIENT_ID = process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID ?? '';

export const googleSignInAvailable = Platform.OS !== 'web' && WEB_CLIENT_ID !== '';

/** Shows Google's account picker. The ID token, or null if the person closed the picker. */
export async function getGoogleIdToken(): Promise<string | null> {
  const { GoogleSignin, isErrorWithCode, isSuccessResponse, statusCodes } = await import('@react-native-google-signin/google-signin');
  GoogleSignin.configure({ webClientId: WEB_CLIENT_ID });
  try {
    await GoogleSignin.hasPlayServices({ showPlayServicesUpdateDialog: true });
    // Forget the last Google account so the picker always shows: shared phones, or a second account
    await GoogleSignin.signOut().catch(() => undefined);
    const res = await GoogleSignin.signIn();
    if (!isSuccessResponse(res)) return null;
    if (!res.data.idToken) throw new Error('Google did not return a sign-in token. Please try again.');
    return res.data.idToken;
  } catch (e) {
    if (isErrorWithCode(e) && (e.code === statusCodes.IN_PROGRESS || e.code === statusCodes.SIGN_IN_CANCELLED)) return null;
    if (isErrorWithCode(e) && e.code === statusCodes.PLAY_SERVICES_NOT_AVAILABLE) {
      throw new Error('Google sign-in needs Google Play services. Use your mobile number or email instead.');
    }
    throw e instanceof Error ? e : new Error('Google sign-in did not work. Please try again.');
  }
}
