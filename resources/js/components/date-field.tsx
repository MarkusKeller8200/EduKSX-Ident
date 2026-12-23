import { DatePicker } from '@eduksx/ui';
import { useRef } from 'react';
import type { ComponentProps } from 'react';

/**
 * Datumsfeld, das ein ungültiges oder nicht erlaubtes Datum nicht verschluckt: `DatePicker` meldet dafür nichts nach aussen, und das
 * Formular ginge mit dem alten oder ohne Datum ab. Getipptes sperrt darum das Absenden, bis der Wert übernommen ist.
 */
export default function DateField({ onChange, ...rest }: ComponentProps<typeof DatePicker>) {
    const typed = useRef<HTMLInputElement | null>(null);

    return (
        <div
            onInput={(event) => {
                if (event.target instanceof HTMLInputElement) {
                    typed.current = event.target;
                    event.target.setCustomValidity('Bitte ein gültiges, hier erlaubtes Datum eingeben oder das Feld leeren.');
                }
            }}
        >
            <DatePicker
                {...rest}
                onChange={(value) => {
                    typed.current?.setCustomValidity('');
                    onChange(value);
                }}
            />
        </div>
    );
}
