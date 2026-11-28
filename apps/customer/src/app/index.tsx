import { Redirect } from 'expo-router';

import { useSession } from '@/lib/session';

/** First stop: no delivery location yet → pick one; otherwise straight to the shop. */
export default function Start() {
  const spot = useSession((s) => s.spot);
  return <Redirect href={spot ? '/home' : '/location'} />;
}
