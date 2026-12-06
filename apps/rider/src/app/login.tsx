import { router } from 'expo-router';
import { useState } from 'react';
import { KeyboardAvoidingView, Platform, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { brand, colors } from '@sprynt/brand';
import { Button, Text } from '@sprynt/ui';

import { api } from '@/lib/api';
import { useSession } from '@/lib/session';

export default function Login() {
  const insets = useSafeAreaInsets();
  const signIn = useSession((s) => s.signIn);
  const [phone, setPhone] = useState('');
  const [otp, setOtp] = useState('');
  const [requestId, setRequestId] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const sendOtp = async () => {
    setError(null);
    if (!/^[6-9]\d{9}$/.test(phone.trim())) {
      setError('Enter a valid 10-digit Indian mobile number.');
      return;
    }
    setBusy(true);
    try {
      const res = await api.request('POST /auth/otp/send', { body: { phone: phone.trim() } });
      setRequestId(res.data.requestId);
    } catch (e) {
      setError(isApiError(e) ? e.message : 'Could not send OTP.');
    } finally {
      setBusy(false);
    }
  };

  const verifyOtp = async () => {
    if (!requestId) return;
    setError(null);
    setBusy(true);
    try {
      const res = await api.request('POST /auth/otp/verify', {
        body: { phone: phone.trim(), requestId, otp: otp.trim(), deviceName: `${brand.apps.rider.displayName} App`, app: 'rider' },
      });
      signIn(res.data.token, res.data.user);
      router.replace('/');
    } catch (e) {
      setError(isApiError(e) ? e.message : 'Invalid OTP.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} className="flex-1 bg-surface">
      <View className="bg-primary px-5 pb-6" style={{ paddingTop: insets.top + 24 }}>
        <Text variant="display" tone="inverse">
          {brand.apps.rider.displayName}
        </Text>
        <Text tone="inverse" className="mt-1 opacity-80">
          Deliver orders in minutes &amp; track earnings
        </Text>
      </View>

      <View className="flex-1 gap-4 p-5">
        {!requestId ? (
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
                placeholder="10-digit mobile (9876543211)"
                placeholderTextColor={colors.ink.faint}
                className="h-12 flex-1 text-base text-ink"
              />
            </View>
            <Button title={busy ? 'Sending...' : 'Send OTP'} size="lg" disabled={busy} onPress={sendOtp} />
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
      </View>
    </KeyboardAvoidingView>
  );
}
