import { useQuery, useQueryClient } from '@tanstack/react-query';
import { type Href, router, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import type { AppConfig, VerifyOtpResponse } from '@sprynt/types';
import { brand, colors } from '@sprynt/brand';
import { Button, Text } from '@sprynt/ui';

import { Field } from '@/components/Field';
import { BackButton } from '@/components/ScreenHeader';
import { api, USE_MOCK } from '@/lib/api';
import { getGoogleIdToken, googleSignInAvailable } from '@/lib/googleSignIn';
import { useSession } from '@/lib/session';
import { BrandedHeaderStatusBar } from '@/theme/BrandedHeaderStatusBar';

type Step = 'phone' | 'email' | 'otp' | 'name';

const DEVICE_NAME = `${Platform.OS} phone`;

/**
 * Phone or email → one-time code → (first time) name, or "Continue with Google" → (first time) name.
 * Then goes on to `next`, e.g. checkout.
 */
export default function Login() {
  const insets = useSafeAreaInsets();
  const { next } = useLocalSearchParams<{ next?: string }>();
  const qc = useQueryClient();
  // Mobile-number sign-in only while the server has an SMS provider (features.phoneLogin); email and Google otherwise.
  // The phone steps stay here for when it is switched on.
  const config = useQuery({ queryKey: ['app-config'], queryFn: async () => (await api.request('GET /app/config')).data, staleTime: Infinity });
  const phoneLogin = config.data?.features.phoneLogin === true;
  const startWithPhone = qc.getQueryData<AppConfig>(['app-config'])?.features.phoneLogin === true;
  const [step, setStep] = useState<Step>(startWithPhone ? 'phone' : 'email');
  const [via, setVia] = useState<'phone' | 'email'>(startWithPhone ? 'phone' : 'email');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [otp, setOtp] = useState('');
  const [name, setName] = useState('');
  const [req, setReq] = useState<{ requestId: string; otpLength: number } | null>(null);
  const [wait, setWait] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // The config said no phone sign-in after the screen opened on it: go to email
  useEffect(() => {
    if (config.data && !phoneLogin && via === 'phone' && step === 'phone') {
      setVia('email');
      setStep('email');
    }
  }, [config.data, phoneLogin, via, step]);

  useEffect(() => {
    if (wait <= 0) return;
    const t = setTimeout(() => setWait((w) => w - 1), 1000);
    return () => clearTimeout(t);
  }, [wait]);

  const done = () => {
    void qc.invalidateQueries();
    if (next) router.replace(next as Href);
    else if (router.canGoBack()) router.back();
    else router.replace('/home');
  };

  const run = async (fn: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await fn();
    } catch (e) {
      setError(isApiError(e) || (e instanceof Error && e.message) ? (e as Error).message : 'Something went wrong. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  const emailLooksValid = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim());

  const switchTo = (next: 'phone' | 'email') => {
    setVia(next);
    setStep(next);
    setError(null);
  };

  const sendOtp = () =>
    run(async () => {
      const r =
        via === 'email'
          ? (await api.request('POST /auth/email/send', { body: { email: email.trim() } })).data
          : (await api.request('POST /auth/otp/send', { body: { phone } })).data;
      setReq({ requestId: r.requestId, otpLength: r.otpLength });
      setWait(r.resendInSec);
      setOtp('');
      setStep('otp');
    });

  const signedIn = (r: VerifyOtpResponse) => {
    useSession.getState().signIn(r.token, r.user);
    if (r.isNewUser || !r.user.name) setStep('name');
    else done();
  };

  const verify = (code: string) =>
    run(async () => {
      if (!req) return;
      const r =
        via === 'email'
          ? (await api.request('POST /auth/email/verify', { body: { email: email.trim(), requestId: req.requestId, otp: code, deviceName: DEVICE_NAME } })).data
          : (await api.request('POST /auth/otp/verify', { body: { phone, requestId: req.requestId, otp: code, deviceName: DEVICE_NAME, app: 'customer' } })).data;
      signedIn(r);
    });

  const signInWithGoogle = () =>
    run(async () => {
      const idToken = await getGoogleIdToken();
      if (!idToken) return; // closed the account picker
      signedIn((await api.request('POST /auth/google', { body: { idToken, deviceName: DEVICE_NAME } })).data);
    });

  const otherWays = (
    <>
      <View className="flex-row items-center gap-3">
        <View className="h-px flex-1 bg-surface-line" />
        <Text variant="caption">or</Text>
        <View className="h-px flex-1 bg-surface-line" />
      </View>
      {googleSignInAvailable && <Button title="Continue with Google" look="outline" size="lg" fullWidth disabled={busy} onPress={signInWithGoogle} />}
      {(via === 'phone' || phoneLogin) && (
        <Pressable accessibilityRole="button" onPress={() => switchTo(via === 'phone' ? 'email' : 'phone')} hitSlop={8} className="self-center">
          <Text variant="label" tone="primary">
            {via === 'phone' ? 'Use email instead' : 'Use mobile number instead'}
          </Text>
        </Pressable>
      )}
    </>
  );

  const saveName = () =>
    run(async () => {
      const u = (await api.request('PATCH /me', { body: { name } })).data;
      useSession.getState().setUser(u);
      done();
    });

  return (
    <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} className="flex-1 bg-surface">
      <View className="bg-primary px-4 pb-6" style={{ paddingTop: insets.top + 8 }}>
        <BrandedHeaderStatusBar />
        <View className="-ml-2 mb-2 self-start rounded-full bg-surface">
          <BackButton />
        </View>
        <Text variant="tiny" tone="accent" className="uppercase tracking-widest">
          {brand.name}
        </Text>
        <Text variant="title" tone="inverse" className="mt-1">
          {step === 'phone' ? 'Sign in with your mobile' : step === 'email' ? 'Sign in with your email' : step === 'otp' ? 'Enter the code' : 'What should we call you?'}
        </Text>
        <Text tone="inverse" className="mt-1 opacity-80">
          {step === 'phone'
            ? 'We’ll text you a one-time code. No password needed.'
            : step === 'email'
              ? 'We’ll email you a one-time code. No password needed.'
              : step === 'otp'
                ? via === 'email'
                  ? `Sent to ${email.trim()}. Check spam if it’s not in your inbox.`
                  : `Sent to +91 ${phone}`
                : 'Your rider will use this name at the door.'}
        </Text>
      </View>

      <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 16 }}>
        {step === 'phone' && (
          <>
            <View className="flex-row items-center gap-2">
              <View className="h-12 justify-center rounded-lg border border-surface-line bg-surface-sunken px-3">
                <Text variant="label">+91</Text>
              </View>
              <TextInput
                autoFocus
                value={phone}
                onChangeText={(t) => setPhone(t.replace(/\D/g, '').slice(0, 10))}
                keyboardType="phone-pad"
                textContentType="telephoneNumber"
                autoComplete="tel"
                placeholder="10-digit mobile number"
                placeholderTextColor={colors.ink.faint}
                accessibilityLabel="Mobile number"
                onSubmitEditing={() => phone.length === 10 && sendOtp()}
                className="h-12 flex-1 rounded-lg border border-surface-line px-3 text-lg tracking-wider text-ink"
              />
            </View>
            <Button title="Get code" size="lg" fullWidth loading={busy} disabled={phone.length !== 10} onPress={sendOtp} />
            {otherWays}
          </>
        )}

        {step === 'email' && (
          <>
            <TextInput
              autoFocus
              value={email}
              onChangeText={(t) => setEmail(t.replace(/\s/g, ''))}
              keyboardType="email-address"
              textContentType="emailAddress"
              autoComplete="email"
              autoCapitalize="none"
              autoCorrect={false}
              placeholder="you@example.com"
              placeholderTextColor={colors.ink.faint}
              accessibilityLabel="Email address"
              onSubmitEditing={() => emailLooksValid && sendOtp()}
              className="h-12 rounded-lg border border-surface-line px-3 text-lg text-ink"
            />
            <Button title="Get code" size="lg" fullWidth loading={busy} disabled={!emailLooksValid} onPress={sendOtp} />
            {otherWays}
          </>
        )}

        {step === 'otp' && req && (
          <>
            <TextInput
              autoFocus
              value={otp}
              onChangeText={(t) => {
                const code = t.replace(/\D/g, '').slice(0, req.otpLength);
                setOtp(code);
                if (code.length === req.otpLength) void verify(code);
              }}
              keyboardType="number-pad"
              textContentType="oneTimeCode"
              autoComplete={via === 'phone' ? 'sms-otp' : 'one-time-code'}
              maxLength={req.otpLength}
              placeholder={'•'.repeat(req.otpLength)}
              placeholderTextColor={colors.ink.faint}
              accessibilityLabel="One-time code"
              className="h-14 rounded-lg border border-surface-line text-center text-2xl font-bold tracking-[12px] text-ink"
            />
            {USE_MOCK && (
              <Text variant="caption" tone="primary" className="text-center">
                Test mode: the code is 123456
              </Text>
            )}
            <Button title="Verify" size="lg" fullWidth loading={busy} disabled={otp.length !== req.otpLength} onPress={() => verify(otp)} />
            <View className="flex-row justify-between">
              <Pressable accessibilityRole="button" onPress={() => setStep(via)} hitSlop={8}>
                <Text variant="label" tone="primary">
                  {via === 'email' ? 'Change email' : 'Change number'}
                </Text>
              </Pressable>
              <Pressable accessibilityRole="button" disabled={wait > 0 || busy} onPress={sendOtp} hitSlop={8}>
                <Text variant="label" tone={wait > 0 ? 'faint' : 'primary'}>
                  {wait > 0 ? `Resend in ${wait}s` : 'Resend code'}
                </Text>
              </Pressable>
            </View>
          </>
        )}

        {step === 'name' && (
          <>
            <Field label="Your name" autoFocus value={name} onChangeText={setName} placeholder="e.g. Priya Sharma" textContentType="name" autoComplete="name" onSubmitEditing={saveName} />
            <Button title="Continue" size="lg" fullWidth loading={busy} disabled={!name.trim()} onPress={saveName} />
          </>
        )}

        {error && (
          <Text variant="label" tone="danger" className="text-center">
            {error}
          </Text>
        )}

        <Text variant="caption" className="text-center">
          By continuing you agree to our Terms and Privacy Policy.
        </Text>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}
