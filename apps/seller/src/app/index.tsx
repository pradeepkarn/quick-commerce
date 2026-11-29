import { Redirect } from 'expo-router';
import { View } from 'react-native';

import { Button, Text } from '@sprynt/ui';

import { useSession } from '@/lib/session';

export default function Index() {
  const token = useSession((s) => s.token);
  const user = useSession((s) => s.user);
  const signOut = useSession((s) => s.signOut);

  if (!token || !user) return <Redirect href="/login" />;
  if (user.isSeller) return <Redirect href="/dashboard" />;

  return (
    <View className="flex-1 items-center justify-center gap-4 bg-surface p-6">
      <Text variant="title" className="text-center">
        Seller access required
      </Text>
      <Text tone="muted" className="text-center">
        Signed in as +91 {user.phone}, which is not an approved seller account.
      </Text>
      <Button title="Sign out" look="outline" onPress={signOut} />
    </View>
  );
}
