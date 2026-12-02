-- Optional operator tool. Select the intended database first; do not auto-run.
-- Requires independently verified actual GCash collection and a review note.
-- Existing order totals/stock/fulfillment and global sales predicates are unchanged.
-- Requires CREATE ROUTINE privileges. The PHP CLI is the alternative on restricted hosts.
DELIMITER $$
CREATE PROCEDURE reconcile_verified_gcash_order8(IN p_verified BOOLEAN, IN p_evidence TEXT)
main: BEGIN
    DECLARE v_order_status VARCHAR(40);
    DECLARE v_method VARCHAR(20);
    DECLARE v_fulfillment VARCHAR(50);
    DECLARE v_total DECIMAL(10,2);
    DECLARE v_user BIGINT UNSIGNED;
    DECLARE v_payment BIGINT UNSIGNED;
    DECLARE v_payment_method VARCHAR(20);
    DECLARE v_payment_status VARCHAR(40);
    DECLARE v_amount DECIMAL(10,2);
    DECLARE v_details LONGTEXT;
    DECLARE v_reviews INT;
    DECLARE v_corrections INT;
    DECLARE v_audits INT;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
    IF p_verified IS NULL OR p_verified<>1 OR p_evidence IS NULL OR OCTET_LENGTH(TRIM(p_evidence)) NOT BETWEEN 8 AND 1000 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Verified collection and an evidence note are required.';
    END IF;
    SET SESSION time_zone='+08:00';
    START TRANSACTION;
    SELECT payment_status,payment_method,fulfillment_status,total,user_id
        INTO v_order_status,v_method,v_fulfillment,v_total,v_user FROM orders WHERE id=8 FOR UPDATE;
    SELECT id,payment_method,status,amount,safe_details_json
        INTO v_payment,v_payment_method,v_payment_status,v_amount,v_details
        FROM payment_records WHERE order_id=8 ORDER BY id DESC LIMIT 1 FOR UPDATE;
    IF v_order_status IS NULL OR v_payment IS NULL OR v_method<>'gcash' OR v_payment_method<>'gcash'
        OR v_fulfillment<>'Delivered' OR v_total<>1090.00 OR v_amount<>1090.00 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Order 8 does not match the expected identity and amount.';
    END IF;
    IF v_details IS NULL OR JSON_VALID(v_details)<>1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment metadata requires manual inspection.';
    END IF;
    IF JSON_TYPE(v_details)<>'OBJECT' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment metadata must be a JSON object.';
    END IF;
    SELECT COUNT(*) INTO v_reviews FROM payment_review_events WHERE order_id=8;
    SELECT COUNT(*) INTO v_corrections FROM payment_review_events WHERE order_id=8
        AND payment_record_id=v_payment AND action_key='legacy_gcash_reconciled';
    SELECT COUNT(*) INTO v_audits FROM audit_logs WHERE event_key='payment.legacy_gcash_reconciled'
        AND JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.order_id'))='8'
        AND JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.payment_record_id'))=CAST(v_payment AS CHAR);
    IF v_order_status='approved' AND v_payment_status='approved' AND v_reviews=1 AND v_corrections=1 AND v_audits=1
        AND JSON_UNQUOTE(JSON_EXTRACT(v_details,'$.legacy_reconciliation'))='true'
        AND JSON_UNQUOTE(JSON_EXTRACT(v_details,'$.legacy_order_id'))='8'
        AND JSON_UNQUOTE(JSON_EXTRACT(v_details,'$.provider_confirmation'))='false' THEN
        COMMIT; SELECT 'already_reconciled' AS result; LEAVE main;
    END IF;
    IF v_order_status<>'succeeded' OR v_payment_status<>'pending' OR v_reviews<>0 OR v_audits<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Conflicting payment state; no correction made.';
    END IF;
    UPDATE orders SET payment_status='approved',updated_at=NOW() WHERE id=8;
    UPDATE payment_records SET status='approved',updated_at=NOW(),
        safe_details_json=JSON_SET(v_details,'$.provider','manual_gcash_review','$.provider_confirmation',JSON_EXTRACT('false','$'),
            '$.requires_staff_review',JSON_EXTRACT('false','$'),'$.legacy_reconciliation',JSON_EXTRACT('true','$'),
            '$.legacy_order_id',8,'$.collection_verified_by_operator',JSON_EXTRACT('true','$'),'$.evidence_note',TRIM(p_evidence))
        WHERE id=v_payment;
    INSERT INTO payment_review_events(order_id,payment_record_id,from_status,to_status,action_key,actor_user_id,created_at)
        VALUES (8,v_payment,'pending','approved','legacy_gcash_reconciled',NULL,NOW());
    INSERT INTO audit_logs(actor_user_id,event_key,target_user_id,details_json,ip_hash,created_at)
        VALUES(NULL,'payment.legacy_gcash_reconciled',v_user,
            JSON_OBJECT('order_id',8,'payment_record_id',v_payment,'before','succeeded','payment_record_before','pending',
                'after','approved','amount','1090.00','provider_confirmation',JSON_EXTRACT('false','$'),
                'collection_verified_by_operator',JSON_EXTRACT('true','$'),'evidence_note',TRIM(p_evidence)),
            SHA2('local-operator-sql-reconciliation',256),NOW());
    COMMIT;
    SELECT 'reconciled' AS result;
END$$
DELIMITER ;
-- No automatic CALL: apply only in the intended store after collection verification.
-- CALL reconcile_verified_gcash_order8(TRUE,'Actual verified collection evidence/reference');
