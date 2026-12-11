import { useQuery } from '@tanstack/react-query';
import { router } from 'expo-router';
import { useState } from 'react';
import { ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { brand, colors } from '@sprynt/brand';
import { Button, Text } from '@sprynt/ui';

import { api } from '@/lib/api';
import { getGoogleIdToken, googleSignInAvailable } from '@/lib/googleSignIn';
import { BackToShopping } from '@/seller/components/BackToShopping';
import { sellerApi } from '@/seller/lib/api';
import { useKeyboardLift, type ScrollViewRef } from '@/seller/lib/keyboard';
import { useSession } from '@/seller/lib/session';
import { BrandedHeaderStatusBar } from '@/theme/BrandedHeaderStatusBar';

/** The server's own reason: a field's message (e.g. "Wrong email or password.") beats the general one. */
function reason(e: unknown, fallback: string): string {
  if (!isApiError(e)) return fallback;
  const firstField = Object.values(e.fields ?? {})[0]?.[0];
  return firstField ?? e.message;
}

export default function Login() {
  const insets = useSafeAreaInsets();
  const keypad = useKeyboardLift<ScrollViewRef>();
  const signIn = useSession((s) => s.signIn);
  // Mobile OTP only while the server has an SMS provider; the OTP steps stay for when it is switched on
  const config = useQuery({ queryKey: ['app-config'], queryFn: async () => (await api.request('GET /app/config')).data, staleTime: Infinity });
  const phoneLogin = config.data?.features.phoneLogin === true;
  // Email + password (same as the seller website) by default; phone OTP as the other way in
  const [mode, setMode] = useState<'email' | 'phone'>('email');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [phone, setPhone] = useState('');
  const [otp, setOtp] = useState('');
  const [requestId, setRequestId] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const passwordLogin = async () => {
    setError(null);
    if (!/^\S+@\S+\.\S+$/.test(email.trim())) {
      setError('Enter the email you use on the seller website.');
      return;
    }
    if (!password) {
      setError('Enter your password.');
      return;
    }
    setBusy(true);
    try {
      const res = await sellerApi.request('POST /auth/login', {
        body: { email: email.trim(), password, deviceName: `${brand.apps.seller.displayName} App` },
      });
      signIn(res.data.token, res.data.user);
      router.replace('/seller');
    } catch (e) {
      setError(reason(e, 'Could not sign in. Check your internet and try again.'));
    } finally {
      setBusy(false);
    }
  };

  // Existing sellers and store staff only: the Google account's email must be the one on the seller account
  const googleLogin = async () => {
    setError(null);
    setBusy(true);
    try {
      const idToken = await getGoogleIdToken();
      if (!idToken) return; // closed the account picker
      const res = await sellerApi.request('POST /auth/google', {
        body: { idToken, deviceName: `${brand.apps.seller.displayName} App` },
      });
      signIn(res.data.token, res.data.user);
      router.replace('/seller');
    } catch (e) {
      setError(isApiError(e) ? reason(e, 'Google sign-in did not work.') : e instanceof Error && e.message ? e.message : 'Google sign-in did not work.');
    } finally {
      setBusy(false);
    }
  };

  const googleButton = googleSignInAvailable ? <Button title="Continue with Google" look="outline" size="lg" disabled={busy} onPress={googleLogin} /> : null;

  const switchMode = (next: 'email' | 'phone') => {
    setMode(next);
    setRequestId(null);
    setOtp('');
    setError(null);
  };

  const sendOtp = async () => {
    setError(null);
    if (!/^[6-9]\d{9}$/.test(phone.trim())) {
      setError('Enter a valid 10-digit Indian mobile number.');
      return;
    }
    setBusy(true);
    try {
      const res = await sellerApi.request('POST /auth/otp/send', { body: { phone: phone.trim() } });
      setRequestId(res.data.requestId);
    } catch (e) {
      setError(reason(e, 'Could not send OTP.'));
    } finally {
      setBusy(false);
    }
  };

  const verifyOtp = async () => {
    if (!requestId) return;
    setError(null);
    setBusy(true);
    try {
      const res = await sellerApi.request('POST /auth/otp/verify', {
        body: { phone: phone.trim(), requestId, otp: otp.trim(), deviceName: `${brand.apps.seller.displayName} App`, app: 'seller' },
      });
      signIn(res.data.token, res.data.user);
      router.replace('/seller');
    } catch (e) {
      setError(reason(e, 'Invalid OTP.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <ScrollView {...keypad.scrollProps} className="flex-1 bg-surface" contentContainerStyle={{ flexGrow: 1, paddingBottom: keypad.pad }}>
      <View className="bg-primary px-5 pb-6" style={{ paddingTop: insets.top + 24 }}>
        <BrandedHeaderStatusBar />
        <Text variant="display" tone="inverse">
          {brand.apps.seller.displayName}
        </Text>
        <Text tone="inverse" className="mt-1 opacity-80">
          Manage your catalogue, stock &amp; barcodes
        </Text>
      </View>

      <View className="flex-1 gap-4 p-5">
        {mode === 'email' ? (
          <>
            <Text variant="heading">Sign in</Text>
            <Text variant="caption" tone="muted">
              Use the email and password from the seller website.
            </Text>
            <TextInput
              value={email}
              onChangeText={setEmail}
              keyboardType="email-address"
              autoCapitalize="none"
              autoCorrect={false}
              autoComplete="email"
              placeholder="Email"
              placeholderTextColor={colors.ink.faint}
              className="h-12 rounded-lg border border-surface-line bg-surface-sunken px-3 text-base text-ink"
            />
            <TextInput
              value={password}
              onChangeText={setPassword}
              secureTextEntry
              autoCapitalize="none"
              autoComplete="password"
              placeholder="Password"
              placeholderTextColor={colors.ink.faint}
              onSubmitEditing={passwordLogin}
              className="h-12 rounded-lg border border-surface-line bg-surface-sunken px-3 text-base text-ink"
            />
            <Button title={busy ? 'Signing in...' : 'Sign In'} size="lg" disabled={busy} onPress={passwordLogin} />
            {googleButton}
            {phoneLogin && <Button title="Use mobile OTP instead" look="ghost" onPress={() => switchMode('phone')} />}
          </>
        ) : !requestId ? (
          <>
            <Text variant="heading">Sign in with mobile</Text>
            <View className="flex-row items-center rounded-lg border border-surface-line bg-surface-sunken px-3">
              <Text variant="label" className="mr-2">
                +91
              </Text>
              <TextInput
                value={phone}
                onChangeText={setPhone}
                keyboardType="number-pad"
                maxLength={10}
                placeholder="10-digit mobile number"
                placeholderTextColor={colors.ink.faint}
                className="h-12 flex-1 text-base text-ink"
              />
            </View>
            <Button title={busy ? 'Sending...' : 'Send OTP'} size="lg" disabled={busy} onPress={sendOtp} />
            {googleButton}
            <Button title="Use email and password instead" look="ghost" onPress={() => switchMode('email')} />
          </>
        ) : (
          <>
            <Text variant="heading">Enter OTP sent to +91 {phone}</Text>
            <TextInput
              value={otp}
              onChangeText={setOtp}
              keyboardType="number-pad"
              maxLength={6}
              placeholder="6-digit OTP (123456 in local)"
              placeholderTextColor={colors.ink.faint}
              className="h-12 rounded-lg border border-surface-line bg-surface-sunken px-3 text-base text-ink"
            />
            <Button title={busy ? 'Verifying...' : 'Verify & Sign In'} size="lg" disabled={busy} onPress={verifyOtp} />
            <Button title="Change number" look="ghost" onPress={() => { setRequestId(null); setOtp(''); setError(null); }} />
          </>
        )}
        {error ? (
          <Text variant="caption" tone="danger">
            {error}
          </Text>
        ) : null}
        <BackToShopping />
      </View>
    </ScrollView>
  );
}
