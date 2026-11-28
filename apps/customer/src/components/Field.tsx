import { TextInput, type TextInputProps, View } from 'react-native';

import { colors } from '@sprynt/brand';
import { cn, Text } from '@sprynt/ui';

export interface FieldProps extends TextInputProps {
  label: string;
  error?: string | null;
  hint?: string;
}

/** Labelled text input with an error line under it. */
export function Field({ label, error, hint, className, ...rest }: FieldProps) {
  return (
    <View className="gap-1">
      <Text variant="label" tone="muted">
        {label}
      </Text>
      <TextInput
        accessibilityLabel={label}
        placeholderTextColor={colors.ink.faint}
        className={cn('h-12 rounded-lg border bg-surface px-3 text-base text-ink', error ? 'border-danger' : 'border-surface-line', className)}
        {...rest}
      />
      {error ? (
        <Text variant="caption" tone="danger">
          {error}
        </Text>
      ) : hint ? (
        <Text variant="caption">{hint}</Text>
      ) : null}
    </View>
  );
}

/** First message for a field from an API validation error. */
export function fieldError(fields: Record<string, string[]> | undefined, name: string): string | null {
  return fields?.[name]?.[0] ?? null;
}
