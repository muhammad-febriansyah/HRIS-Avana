import { useEffect, useRef, useState } from 'react';
import { C, hexA } from '@/lib/avana';

interface PinInputProps {
    value: string;
    onChange: (value: string) => void;
    length?: number;
    /** Show dots instead of digits — for a PIN, not for an emailed code. */
    masked?: boolean;
    autoFocus?: boolean;
    disabled?: boolean;
    invalid?: boolean;
    ariaLabel: string;
    /** Bump to replay the shake, e.g. after a wrong PIN. */
    shakeKey?: number;
}

/**
 * A row of digit boxes driven by one invisible input.
 *
 * One real input rather than six: paste, backspace, the phone's numeric
 * keypad and password managers all behave exactly as they do on any other
 * field, and the boxes are only a picture of its value.
 */
export function PinInput({
    value,
    onChange,
    length = 6,
    masked = false,
    autoFocus = false,
    disabled = false,
    invalid = false,
    ariaLabel,
    shakeKey = 0,
}: PinInputProps) {
    const inputRef = useRef<HTMLInputElement>(null);
    const [focused, setFocused] = useState(false);

    useEffect(() => {
        if (autoFocus && !disabled) {
            // After the dialog's own open animation has placed it.
            const timer = window.setTimeout(
                () => inputRef.current?.focus(),
                60,
            );

            return () => window.clearTimeout(timer);
        }
    }, [autoFocus, disabled]);

    const activeIndex = Math.min(value.length, length - 1);
    const tone = invalid ? C.red : C.primary;

    return (
        <div
            onClick={() => inputRef.current?.focus()}
            style={{
                position: 'relative',
                width: '100%',
                maxWidth: 316,
                margin: '0 auto',
            }}
        >
            <style>{`
                @keyframes avnPinShake {
                    10%, 90% { transform: translateX(-1px); }
                    20%, 80% { transform: translateX(3px); }
                    30%, 50%, 70% { transform: translateX(-5px); }
                    40%, 60% { transform: translateX(5px); }
                }
                .avn-pin-shake { animation: avnPinShake .42s cubic-bezier(.36,.07,.19,.97) both; }
                @keyframes avnPinCaret { 0%, 100% { opacity: 1; } 50% { opacity: 0; } }
            `}</style>

            {/* Keyed on shakeKey so a bump remounts — and so replays — the
                shake on the boxes alone; the input below keeps its focus. */}
            <div
                key={shakeKey}
                className={shakeKey > 0 ? 'avn-pin-shake' : undefined}
                style={{ display: 'flex', gap: 8 }}
            >
                {Array.from({ length }, (_, index) => {
                    const digit = value[index];
                    const isActive =
                        focused &&
                        !disabled &&
                        index === activeIndex &&
                        value.length < length;
                    const isFilled = digit !== undefined;

                    return (
                        <div
                            key={index}
                            aria-hidden
                            style={{
                                flex: '1 1 0',
                                minWidth: 0,
                                height: 54,
                                borderRadius: 12,
                                display: 'flex',
                                alignItems: 'center',
                                justifyContent: 'center',
                                fontSize: masked ? 22 : 21,
                                fontWeight: 600,
                                color: C.navy,
                                fontVariantNumeric: 'tabular-nums',
                                background: disabled ? C.surface : '#fff',
                                border: `1.5px solid ${
                                    isActive
                                        ? tone
                                        : invalid
                                          ? hexA(C.red, 0.45)
                                          : isFilled
                                            ? hexA(C.primary, 0.35)
                                            : C.border
                                }`,
                                boxShadow: isActive
                                    ? `0 0 0 4px ${hexA(tone, 0.12)}`
                                    : 'none',
                                transition:
                                    'border-color .15s, box-shadow .15s',
                            }}
                        >
                            {isFilled ? (
                                masked ? (
                                    <span
                                        style={{
                                            width: 11,
                                            height: 11,
                                            borderRadius: 999,
                                            background: C.navy,
                                        }}
                                    />
                                ) : (
                                    digit
                                )
                            ) : isActive ? (
                                <span
                                    style={{
                                        width: 2,
                                        height: 22,
                                        borderRadius: 2,
                                        background: tone,
                                        animation:
                                            'avnPinCaret 1s step-end infinite',
                                    }}
                                />
                            ) : null}
                        </div>
                    );
                })}
            </div>

            <input
                ref={inputRef}
                value={value}
                onChange={(event) =>
                    onChange(
                        event.target.value.replace(/\D/g, '').slice(0, length),
                    )
                }
                onFocus={() => setFocused(true)}
                onBlur={() => setFocused(false)}
                disabled={disabled}
                inputMode="numeric"
                pattern="[0-9]*"
                autoComplete={masked ? 'off' : 'one-time-code'}
                maxLength={length}
                aria-label={ariaLabel}
                aria-invalid={invalid}
                style={{
                    position: 'absolute',
                    inset: 0,
                    width: '100%',
                    height: '100%',
                    opacity: 0,
                    cursor: disabled ? 'not-allowed' : 'text',
                    // Keep iOS from zooming into the field on focus.
                    fontSize: 16,
                    caretColor: 'transparent',
                }}
            />
        </div>
    );
}
