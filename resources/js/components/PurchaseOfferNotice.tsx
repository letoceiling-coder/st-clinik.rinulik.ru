/** Ссылка на оферту рядом с платёжными действиями кабинета клиники. */
export default function PurchaseOfferNotice() {
    return (
        <p className="text-xs text-muted purchase-offer-notice">
            Оплачивая, вы принимаете{' '}
            <a href="/offer" target="_blank" rel="noopener noreferrer" className="link">
                оферту
            </a>
            .
        </p>
    );
}