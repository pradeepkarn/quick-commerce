import Ionicons from '@expo/vector-icons/Ionicons';
import { router } from 'expo-router';
import { View } from 'react-native';

import { Button, Text } from '@sprynt/ui';

import { useTheme } from '@/lib/theme';

export function SignInPrompt({ icon, title, text, next }: { icon: keyof typeof Ionicons.glyphMap; title: string; text: string; next?: string }) {
  const { colors } = useTheme();
  return (
    <View className="flex-1 items-center justify-center gap-3 px-10">
      <Ionicons name={icon} size={56} color={colors.primary[300]} />
      <Text variant="heading" className="text-center">
        {title}
      </Text>
      <Text tone="muted" className="text-center">
        {text}
      </Text>
      <Button title="Sign in" className="mt-2" onPress={() => router.push({ pathname: '/login', params: next ? { next } : {} })} />
    </View>
  );
}
