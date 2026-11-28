import { create } from 'zustand';

interface ToastState {
  message: string | null;
  id: number;
}

export const useToast = create<ToastState>(() => ({ message: null, id: 0 }));

let timer: ReturnType<typeof setTimeout> | undefined;

/** Shows a short message at the bottom of the screen for 3 seconds. */
export function toast(message: string): void {
  useToast.setState((s) => ({ message, id: s.id + 1 }));
  clearTimeout(timer);
  timer = setTimeout(() => useToast.setState({ message: null }), 3000);
}
