import { useQueryClient } from '@tanstack/react-query';
import { type Href, router, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { brand, colors } from '@sprynt/brand';
import { Button, Text } from '@sprynt/ui';

import { Field } from '@/components/Field';
import { BackButton } from '@/components/ScreenHeader';
import { api, USE_MOCK } from '@/lib/api';
import { useSession } from '@/lib/session';
import { BrandedHeaderStatusBar } from '@/theme/BrandedHeaderStatusBar';

type Step = 'phone' | 'otp' | 'name';

/** Phone → one-time code → (first time) name. Then goes on to `next`, e.g. checkout. */
export default function Login() {
  const insets = useSafeAreaInsets();
  const { next } = useLocalSearchParams<{ next?: string }>();
  const qc = useQueryClient();
  const [step, setStep] = useState<Step>('phone');
  const [phone, setPhone] = useState('');
  const [otp, setOtp] = useState('');
  const [name, setName] = useState('');
  const [req, setReq] = useState<{ requestId: string; otpLength: number } | null>(null);
  const [wait, setWait] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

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
      setError(isApiError(e) ? e.message : 'Something went wrong. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  const sendOtp = () =>
    run(async () => {
      const r = (await api.request('POST /auth/otp/send', { body: { phone } })).data;
      setReq({ requestId: r.requestId, otpLength: r.otpLength });
      setWait(r.resendInSec);
      setOtp('');
      setStep('otp');
    });

  const verify = (code: string) =>
    run(async () => {
      if (!req) return;
      const r = (await api.request('POST /auth/otp/verify', { body: { phone, requestId: req.requestId, otp: code, deviceName: `${Platform.OS} phone`, app: 'customer' } })).data;
      useSession.getState().signIn(r.token, r.user);
      if (r.isNewUser || !r.user.name) setStep('name');
      else done();
    });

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
          {step === 'phone' ? 'Sign in with your mobile' : step === 'otp' ? 'Enter the code' : 'What should we call you?'}
        </Text>
        <Text tone="inverse" className="mt-1 opacity-80">
          {step === 'phone' ? 'We’ll text you a one-time code. No password needed.' : step === 'otp' ? `Sent to +91 ${phone}` : 'Your rider will use this name at the door.'}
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
              autoComplete="sms-otp"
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
              <Pressable accessibilityRole="button" onPress={() => setStep('phone')} hitSlop={8}>
                <Text variant="label" tone="primary">
                  Change number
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
