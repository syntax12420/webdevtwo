<?php
declare(strict_types=1);

/** SQL predicate for recorded gross sales; sandbox card payments are excluded. */
function recognized_payment_sql(string $alias = 'o'): string
{
    if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $alias)) {
        throw new InvalidArgumentException('Invalid SQL alias.');
    }
    return "($alias.fulfillment_status <> 'Cancelled' AND (
        ($alias.payment_method='cod' AND $alias.payment_status='cod_collected')
        OR ($alias.payment_method='gcash' AND $alias.payment_status='approved')
        OR ($alias.payment_method='card' AND $alias.payment_status='approved' AND EXISTS (
            SELECT 1 FROM payment_records paid_card
            WHERE paid_card.id=(SELECT MAX(latest_card.id) FROM payment_records latest_card
                WHERE latest_card.order_id=$alias.id AND latest_card.payment_method='card')
              AND paid_card.status='approved'
              AND JSON_UNQUOTE(JSON_EXTRACT(paid_card.safe_details_json,'$.provider_confirmation'))='true'
              AND JSON_UNQUOTE(JSON_EXTRACT(paid_card.safe_details_json,'$.livemode'))='true'
        ))
    ))";
}
