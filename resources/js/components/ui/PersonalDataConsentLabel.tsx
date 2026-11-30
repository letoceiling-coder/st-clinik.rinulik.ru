import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

export function PersonalDataConsentLabel({ suffix }: { suffix?: ReactNode }): ReactNode {
    return (
        <>
            Согласен на обработку персональных данных (
            <Link href="/consent" className="link" target="_blank" rel="noopener noreferrer">
                согласие
            </Link>
            ,{' '}
            <Link href="/privacy" className="link" target="_blank" rel="noopener noreferrer">
                политика
            </Link>
            ){suffix ?? null}
        </>
    );
}