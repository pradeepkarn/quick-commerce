import { Button } from '@sprynt/ui';

import { switchAppMode } from '@/mode/coordinator';

export function BackToShopping() {
  return <Button title="Back to shopping" look="ghost" onPress={() => void switchAppMode('customer')} />;
}
