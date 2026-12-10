import type { AppName } from '@sprynt/types';

import type { Transport } from './client';
import { ApiError } from './errors';
import { abortAll } from './http';

export type AppMode = Extract<AppName, 'customer' | 'seller'>;

type ModeListener = (mode: AppMode) => void;

let mode: AppMode = 'customer';
const listeners = new Set<ModeListener>();

export function getMode(): AppMode {
  return mode;
}

export function setMode(nextMode: AppMode): void {
  if (mode === nextMode) return;
  const previousMode = mode;
  mode = nextMode;
  abortAll(previousMode);
  for (const listener of listeners) listener(nextMode);
}

export function onModeChange(listener: ModeListener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** Guard the client's app, including endpoint keys shared by both modes. */
export function guardedTransport(app: AppMode, inner: Transport): Transport {
  return {
    async send(req) {
      if (getMode() !== app) {
        throw new ApiError(0, { code: 'wrong_mode', message: `The ${app} app mode is inactive.` });
      }
      return inner.send(req);
    },
  };
}
