import { useEffect, useRef, useState, type ComponentRef } from 'react';
import {
  Keyboard,
  Platform,
  TextInput,
  type KeyboardEvent,
  type NativeScrollEvent,
  type NativeSyntheticEvent,
  type ScrollView,
  type View,
} from 'react-native';

/** A ScrollView as a ref holds it. */
export type ScrollViewRef = ComponentRef<typeof ScrollView>;

/** Anything that scrolls: a ScrollView or a FlatList. */
type Scrollable = ScrollViewRef | { scrollToOffset(params: { offset: number; animated?: boolean }): void };

/** Space kept between the field and the top of the keypad. */
const GAP = 24;

const SHOW = Platform.OS === 'ios' ? 'keyboardWillShow' : 'keyboardDidShow';
const HIDE = Platform.OS === 'ios' ? 'keyboardWillHide' : 'keyboardDidHide';
/** iOS reports before the keypad moves; let the extra bottom space lay out first. */
const SETTLE_MS = Platform.OS === 'ios' ? 250 : 60;

/**
 * Keeps the field being typed in above the keypad, on a ScrollView or FlatList. Measures where the focused field is
 * against the top of the keypad and scrolls by the overlap, so it works whether or not Android shrinks the window.
 * Spread `scrollProps` on the list and add `pad` to its bottom padding (room to scroll the last field up).
 */
export function useKeyboardLift<T extends Scrollable>() {
  const ref = useRef<T>(null);
  const offset = useRef(0);
  const [pad, setPad] = useState(0);

  useEffect(() => {
    if (Platform.OS === 'web') return;
    const show = Keyboard.addListener(SHOW, (e: KeyboardEvent) => {
      const keypadTop = e.endCoordinates.screenY;
      setPad(e.endCoordinates.height);
      setTimeout(() => {
        const input = TextInput.State.currentlyFocusedInput();
        const list = ref.current;
        if (!input || !list) return;
        input.measureInWindow((_x, y, _w, h) => {
          const overlap = y + h + GAP - keypadTop;
          if (overlap <= 0) return;
          const to = offset.current + overlap;
          if ('scrollToOffset' in list) list.scrollToOffset({ offset: to, animated: true });
          else list.scrollTo({ y: to, animated: true });
        });
      }, SETTLE_MS);
    });
    const hide = Keyboard.addListener(HIDE, () => setPad(0));
    return () => {
      show.remove();
      hide.remove();
    };
  }, []);

  return {
    pad,
    scrollProps: {
      ref,
      onScroll: (e: NativeSyntheticEvent<NativeScrollEvent>) => {
        offset.current = e.nativeEvent.contentOffset.y;
      },
      scrollEventThrottle: 16,
      keyboardShouldPersistTaps: 'handled' as const,
    },
  };
}

/**
 * For a bottom sheet: how far to lift it so its bottom sits on the keypad. Put `ref` on the sheet and add `lift` to
 * its bottom padding. Zero when the window already shrank for the keypad.
 */
export function useSheetLift() {
  const ref = useRef<ComponentRef<typeof View>>(null);
  const [lift, setLift] = useState(0);

  useEffect(() => {
    if (Platform.OS === 'web') return;
    const show = Keyboard.addListener(SHOW, (e: KeyboardEvent) => {
      const keypadTop = e.endCoordinates.screenY;
      ref.current?.measureInWindow((_x, y, _w, h) => setLift(Math.max(0, y + h - keypadTop)));
    });
    const hide = Keyboard.addListener(HIDE, () => setLift(0));
    return () => {
      show.remove();
      hide.remove();
    };
  }, []);

  return { ref, lift };
}
