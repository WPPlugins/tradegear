<?php
/**
 * WooCommerce order help: verified lookup, delivery status and the one permitted amendment.
 *
 * This is the merchant-side adapter. It resolves a reference through Woo CRUD, reads the order
 * through Woo (HPOS and legacy storage), submits that native snapshot to Spring, and — after
 * Spring has claimed and journaled a confirmed proposal — performs the exact frozen patch and
 * posts an authenticated result back. The browser never receives a Woo credential and the cloud
 * never calls a merchant URL.
 *
 * Cancellations, refunds, deletions, payment/fulfilment status and quantity/price changes have
 * no route here. The patch is allowlisted by the server and re-checked against this store before
 * the write; a generic field map cannot become one of those operations.
 */
if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { exit; }

class TradeGear_Orders
{
    const ROUTE = 'sd-translate/v1';
    // The per-site key that signs "ask about this order" email links, fetched from the
    // assistant service by cron. Kept out of the autoloaded options.
    const LINK_OPTION = 'tradegear_order_link';
    // The service's answer about what this site may do. The workspace owns the switch; this
    // copy is refreshed hourly so a connection-code site follows it without a local checkbox.
    const CAPABILITIES_OPTION = 'tradegear_order_capabilities';

    /** Everything order help needs except the feature switch: a usable credential and Woo. */
    public static function credentials_ready(?array $cfg = null): bool
    {
        $cfg = $cfg ?? TradeGear_Assistant::config();
        return !empty($cfg['enabled'])
            && is_string($cfg['commerce_key'] ?? null) && strlen((string)$cfg['commerce_key']) >= 32
            && is_string($cfg['api_url'] ?? null) && strpos((string)$cfg['api_url'], 'https://') === 0
            && is_string($cfg['site_id'] ?? null) && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', (string)$cfg['site_id'])
            && class_exists('WooCommerce');
    }

    /** The workspace's lookup switch. Manual installations keep their local option. */
    public static function lookup_on(array $cfg): bool
    {
        if (TradeGear_Config::manual_connection()) { return !empty($cfg['orders_enabled']); }
        $capabilities = get_option(self::CAPABILITIES_OPTION, null);
        return is_array($capabilities) && ($capabilities['lookup'] ?? null) === true;
    }

    /** The workspace's amendment switch; it can never be on while lookup is off. */
    public static function amendments_on(array $cfg): bool
    {
        if (TradeGear_Config::manual_connection()) {
            return !empty($cfg['orders_enabled']) && !empty($cfg['amendments_enabled']);
        }
        $capabilities = get_option(self::CAPABILITIES_OPTION, null);
        return is_array($capabilities) && ($capabilities['lookup'] ?? null) === true
            && ($capabilities['amendments'] ?? null) === true;
    }

    public static function configured(?array $cfg = null): bool
    {
        $cfg = $cfg ?? TradeGear_Assistant::config();
        return self::credentials_ready($cfg) && self::lookup_on($cfg);
    }

    /**
     * Every shopper-visible word of the order panel, in the visitor's language.
     *
     * One table for the markup, the browser panel and the order panel's own replies, so the
     * panel cannot speak two languages at once. English is the exact wording the panel used
     * before it followed the page; a language whose wording is already in the Shopify theme
     * extension's locale files uses that wording, so a shopper meets the same words on both
     * platforms. Values with a variable part carry %s; the browser fills them with format().
     */
    public static function strings(string $language): array
    {
        $all = [
            'en' => [
                'open_button' => 'Your orders',
                'sign_in_prompt' => 'Sign in to your account to see your orders.',
                'sign_in' => 'Sign in',
                'no_orders' => 'No orders in the last 60 days.',
                'order_heading' => 'Order %s',
                'placed' => 'Placed',
                'placed_lower' => 'placed',
                'payment' => 'Payment',
                'delivery' => 'Delivery',
                'expected' => 'Expected',
                'checked' => 'Checked %s',
                'refresh' => 'Refresh',
                'back' => 'Back to your orders',
                'track' => 'Track',
                'no_tracking' => 'No tracking number yet.',
                'label_separator' => ': ',
                'separator' => ' · ',
                'not_available' => 'That order is not available.',
                'too_many' => 'Too many tries. Please wait a few minutes and try again.',
                'trouble' => 'Order help is having trouble just now. Try again.',
                'payment_paid' => 'Paid',
                'payment_pending' => 'Payment pending',
                'payment_authorized' => 'Payment authorised',
                'payment_partially_paid' => 'Partly paid',
                'payment_partially_refunded' => 'Partly refunded',
                'payment_refunded' => 'Refunded',
                'payment_voided' => 'Payment cancelled',
                'payment_expired' => 'Payment expired',
                'payment_cancelled' => 'Order cancelled',
                'delivery_unfulfilled' => 'Not shipped yet',
                'delivery_processing' => 'Being prepared',
                'delivery_partly_dispatched' => 'Partly shipped',
                'delivery_dispatched' => 'On its way',
                'delivery_delivered' => 'Delivered',
                'delivery_closed' => 'Closed',
                'delivery_unknown' => 'Not known yet',
                'title' => 'Order help',
                'order_reference' => 'Order reference',
                'email' => 'Email used for the order',
                'send_code' => 'Send verification code',
                'code' => 'Verification code',
                'verify' => 'Verify order',
                'amend_title' => 'Correct the shipping address',
                'amend_note' => 'Only the address you confirm is changed. The order must not have been handed to fulfilment.',
                'address1' => 'Address line 1',
                'address2' => 'Address line 2',
                'city' => 'City',
                'state' => 'State / region',
                'postcode' => 'Postcode',
                'show_change' => 'Show exact change',
                'case_title' => 'Talk to a person about this order',
                'case_note' => 'The shop\'s team will read your message in their language and reply here in yours. Your order is shared only if you agree.',
                'contact' => 'Contact email',
                'consent' => 'I agree to share this order with the shop\'s team',
                'open_case' => 'Send to the team',
                'message' => 'Add a message',
                'send_message' => 'Send message',
                'close' => 'Close order help',
                'unavailable' => 'Order help is temporarily unavailable.',
                'expired_session' => 'The code or this chat session has expired. Reopen the chat and try again.',
                'verify_again' => 'Verify the order again to continue.',
                'active_action' => 'A change is already being checked for this order. Wait for its result before trying another.',
                'order_changed' => 'The order changed while you were looking. Refresh the status and review it again.',
                'step_expired' => 'This step has expired. Start again.',
                'unavailable_shortly' => 'Order help is temporarily unavailable. Try again shortly.',
                'step_failed' => 'That order step could not be completed. Check the details and try again.',
                'carrier' => 'Carrier',
                'shipping_address' => 'Shipping address: %s',
                'unknown' => 'unknown',
                'confirm_title' => 'Confirm this exact change',
                'field' => 'Field',
                'now' => 'Now',
                'after' => 'After',
                'confirm_note' => 'This change is not made until you confirm it. The shop checks the order again before writing.',
                'confirm_button' => 'Confirm address correction',
                'case_heading' => 'Sent to the team',
                'handling_team' => 'with the shop team',
                'handling_assistant' => 'with the assistant',
                'from_you' => 'You',
                'from_shop' => 'Shop',
                'case_reviewing' => 'Waiting for the team. They\'ll reply here.',
                'sent_notice' => 'If those details match an order, we sent a code to the email on it.',
                'change_required' => 'Change at least one address field first.',
                'saved_ok' => 'The address correction was saved by the shop.',
                'not_made' => 'The shop did not make the change. Nothing was altered.',
                'checking' => 'The shop is checking whether the change was saved. Do not repeat the edit; reopen this panel for the result.',
                'case_contact_required' => 'Enter your email and agree to share this order.',
                'the_order' => 'the order',
                'opening' => 'Opening your order…',
                'link_expired' => 'This link has expired. Enter your order details to get a code.',
                'link_failed' => 'This link could not be used. Enter your order details to get a code.',
                'case_status_open' => 'Waiting for the team',
                'case_status_closed' => 'The team replied',
                'case_status_resolved' => 'The team replied',
                'payment_on_hold' => 'On hold',
                'payment_failed' => 'Payment failed',
            ],
            'de' => [
                'open_button' => 'Ihre Bestellungen',
                'sign_in_prompt' => 'Melden Sie sich in Ihrem Kundenkonto an, um Ihre Bestellungen zu sehen.',
                'sign_in' => 'Anmelden',
                'no_orders' => 'Keine Bestellungen in den letzten 60 Tagen.',
                'order_heading' => 'Bestellung %s',
                'placed' => 'Aufgegeben am',
                'placed_lower' => 'aufgegeben am',
                'payment' => 'Zahlung',
                'delivery' => 'Lieferung',
                'expected' => 'Voraussichtlich am',
                'checked' => 'Geprüft am %s',
                'refresh' => 'Aktualisieren',
                'back' => 'Zurück zu Ihren Bestellungen',
                'track' => 'Verfolgen',
                'no_tracking' => 'Noch keine Sendungsnummer.',
                'label_separator' => ': ',
                'separator' => ' · ',
                'not_available' => 'Diese Bestellung ist nicht verfügbar.',
                'too_many' => 'Zu viele Versuche. Bitte warten Sie ein paar Minuten und versuchen Sie es erneut.',
                'trouble' => 'Die Bestellhilfe hat gerade Probleme. Versuchen Sie es erneut.',
                'payment_paid' => 'Bezahlt',
                'payment_pending' => 'Zahlung ausstehend',
                'payment_authorized' => 'Zahlung autorisiert',
                'payment_partially_paid' => 'Teilweise bezahlt',
                'payment_partially_refunded' => 'Teilweise erstattet',
                'payment_refunded' => 'Erstattet',
                'payment_voided' => 'Zahlung storniert',
                'payment_expired' => 'Zahlung abgelaufen',
                'payment_cancelled' => 'Bestellung storniert',
                'delivery_unfulfilled' => 'Noch nicht versandt',
                'delivery_processing' => 'In Vorbereitung',
                'delivery_partly_dispatched' => 'Teilweise versandt',
                'delivery_dispatched' => 'Unterwegs',
                'delivery_delivered' => 'Zugestellt',
                'delivery_closed' => 'Abgeschlossen',
                'delivery_unknown' => 'Noch nicht bekannt',
                'title' => 'Bestellhilfe',
                'order_reference' => 'Bestellnummer',
                'email' => 'E-Mail-Adresse der Bestellung',
                'send_code' => 'Bestätigungscode senden',
                'code' => 'Bestätigungscode',
                'verify' => 'Bestellung bestätigen',
                'amend_title' => 'Lieferadresse korrigieren',
                'amend_note' => 'Nur die Adresse, die Sie bestätigen, wird geändert. Die Bestellung darf noch nicht an die Kommissionierung übergeben worden sein.',
                'address1' => 'Adresszeile 1',
                'address2' => 'Adresszeile 2',
                'city' => 'Ort',
                'state' => 'Bundesland / Region',
                'postcode' => 'Postleitzahl',
                'show_change' => 'Genaue Änderung anzeigen',
                'case_title' => 'Mit einer Person über diese Bestellung sprechen',
                'case_note' => 'Das Team des Shops liest Ihre Nachricht in seiner Sprache und antwortet hier in Ihrer. Ihre Bestellung wird nur geteilt, wenn Sie zustimmen.',
                'contact' => 'Kontakt-E-Mail',
                'consent' => 'Ich stimme zu, diese Bestellung mit dem Team des Shops zu teilen',
                'open_case' => 'An das Team senden',
                'message' => 'Nachricht hinzufügen',
                'send_message' => 'Nachricht senden',
                'close' => 'Bestellhilfe schließen',
                'unavailable' => 'Die Bestellhilfe ist vorübergehend nicht verfügbar.',
                'expired_session' => 'Der Code oder diese Chat-Sitzung ist abgelaufen. Öffnen Sie den Chat erneut und versuchen Sie es noch einmal.',
                'verify_again' => 'Bestätigen Sie die Bestellung erneut, um fortzufahren.',
                'active_action' => 'Für diese Bestellung wird bereits eine Änderung geprüft. Warten Sie auf das Ergebnis, bevor Sie eine weitere versuchen.',
                'order_changed' => 'Die Bestellung hat sich während Ihrer Ansicht geändert. Aktualisieren Sie den Status und prüfen Sie sie erneut.',
                'step_expired' => 'Dieser Schritt ist abgelaufen. Beginnen Sie erneut.',
                'unavailable_shortly' => 'Die Bestellhilfe ist vorübergehend nicht verfügbar. Versuchen Sie es gleich noch einmal.',
                'step_failed' => 'Dieser Bestellschritt konnte nicht abgeschlossen werden. Prüfen Sie die Angaben und versuchen Sie es erneut.',
                'carrier' => 'Versanddienstleister',
                'shipping_address' => 'Lieferadresse: %s',
                'unknown' => 'unbekannt',
                'confirm_title' => 'Diese genaue Änderung bestätigen',
                'field' => 'Feld',
                'now' => 'Jetzt',
                'after' => 'Danach',
                'confirm_note' => 'Diese Änderung wird erst vorgenommen, wenn Sie sie bestätigen. Der Shop prüft die Bestellung vor dem Schreiben erneut.',
                'confirm_button' => 'Adresskorrektur bestätigen',
                'case_heading' => 'An das Team gesendet',
                'handling_team' => 'beim Shop-Team',
                'handling_assistant' => 'beim Assistenten',
                'from_you' => 'Sie',
                'from_shop' => 'Shop',
                'case_reviewing' => 'Wartet auf das Team. Es antwortet hier.',
                'sent_notice' => 'Wenn die Angaben zu einer Bestellung passen, haben wir einen Code an die dort hinterlegte E-Mail-Adresse gesendet.',
                'change_required' => 'Ändern Sie zuerst mindestens ein Adressfeld.',
                'saved_ok' => 'Die Adresskorrektur wurde vom Shop gespeichert.',
                'not_made' => 'Der Shop hat die Änderung nicht vorgenommen. Es wurde nichts geändert.',
                'checking' => 'Der Shop prüft, ob die Änderung gespeichert wurde. Wiederholen Sie die Bearbeitung nicht; öffnen Sie dieses Fenster erneut, um das Ergebnis zu sehen.',
                'case_contact_required' => 'Geben Sie Ihre E-Mail-Adresse ein und stimmen Sie zu, diese Bestellung zu teilen.',
                'the_order' => 'die Bestellung',
                'opening' => 'Ihre Bestellung wird geöffnet…',
                'link_expired' => 'Dieser Link ist abgelaufen. Geben Sie Ihre Bestelldaten ein, um einen Code zu erhalten.',
                'link_failed' => 'Dieser Link konnte nicht verwendet werden. Geben Sie Ihre Bestelldaten ein, um einen Code zu erhalten.',
                'case_status_open' => 'Wartet auf das Team',
                'case_status_closed' => 'Das Team hat geantwortet',
                'case_status_resolved' => 'Das Team hat geantwortet',
                'payment_on_hold' => 'Zurückgestellt',
                'payment_failed' => 'Zahlung fehlgeschlagen',
            ],
            'es' => [
                'open_button' => 'Tus pedidos',
                'sign_in_prompt' => 'Inicia sesión en tu cuenta para ver tus pedidos.',
                'sign_in' => 'Iniciar sesión',
                'no_orders' => 'No hay pedidos en los últimos 60 días.',
                'order_heading' => 'Pedido %s',
                'placed' => 'Realizado el',
                'placed_lower' => 'realizado el',
                'payment' => 'Pago',
                'delivery' => 'Entrega',
                'expected' => 'Prevista para el',
                'checked' => 'Comprobado el %s',
                'refresh' => 'Actualizar',
                'back' => 'Volver a tus pedidos',
                'track' => 'Seguir',
                'no_tracking' => 'Aún no hay número de seguimiento.',
                'label_separator' => ': ',
                'separator' => ' · ',
                'not_available' => 'Ese pedido no está disponible.',
                'too_many' => 'Demasiados intentos. Inténtalo de nuevo en unos minutos.',
                'trouble' => 'La ayuda con el pedido tiene problemas ahora mismo. Inténtalo de nuevo.',
                'payment_paid' => 'Pagado',
                'payment_pending' => 'Pago pendiente',
                'payment_authorized' => 'Pago autorizado',
                'payment_partially_paid' => 'Pagado en parte',
                'payment_partially_refunded' => 'Reembolsado en parte',
                'payment_refunded' => 'Reembolsado',
                'payment_voided' => 'Pago cancelado',
                'payment_expired' => 'Pago caducado',
                'payment_cancelled' => 'Pedido cancelado',
                'delivery_unfulfilled' => 'Aún no enviado',
                'delivery_processing' => 'En preparación',
                'delivery_partly_dispatched' => 'Enviado en parte',
                'delivery_dispatched' => 'En camino',
                'delivery_delivered' => 'Entregado',
                'delivery_closed' => 'Cerrado',
                'delivery_unknown' => 'Aún no se sabe',
                'title' => 'Ayuda con el pedido',
                'order_reference' => 'Referencia del pedido',
                'email' => 'Correo electrónico del pedido',
                'send_code' => 'Enviar código de verificación',
                'code' => 'Código de verificación',
                'verify' => 'Verificar pedido',
                'amend_title' => 'Corrige la dirección de envío',
                'amend_note' => 'Solo se cambia la dirección que confirmes. El pedido no debe haberse entregado aún a preparación.',
                'address1' => 'Dirección línea 1',
                'address2' => 'Dirección línea 2',
                'city' => 'Ciudad',
                'state' => 'Provincia / región',
                'postcode' => 'Código postal',
                'show_change' => 'Ver el cambio exacto',
                'case_title' => 'Habla con una persona sobre este pedido',
                'case_note' => 'El equipo de la tienda leerá tu mensaje en su idioma y te responderá aquí en el tuyo. Tu pedido solo se comparte si aceptas.',
                'contact' => 'Correo de contacto',
                'consent' => 'Acepto compartir este pedido con el equipo de la tienda',
                'open_case' => 'Enviar al equipo',
                'message' => 'Añade un mensaje',
                'send_message' => 'Enviar mensaje',
                'close' => 'Cerrar la ayuda con el pedido',
                'unavailable' => 'La ayuda con el pedido no está disponible temporalmente.',
                'expired_session' => 'El código o esta sesión de chat ha caducado. Vuelve a abrir el chat e inténtalo de nuevo.',
                'verify_again' => 'Vuelve a verificar el pedido para continuar.',
                'active_action' => 'Ya se está revisando un cambio para este pedido. Espera el resultado antes de intentar otro.',
                'order_changed' => 'El pedido cambió mientras lo estabas viendo. Actualiza el estado y revísalo de nuevo.',
                'step_expired' => 'Este paso ha caducado. Empieza de nuevo.',
                'unavailable_shortly' => 'La ayuda con el pedido no está disponible temporalmente. Inténtalo de nuevo en breve.',
                'step_failed' => 'No se pudo completar ese paso del pedido. Revisa los datos e inténtalo de nuevo.',
                'carrier' => 'Transportista',
                'shipping_address' => 'Dirección de envío: %s',
                'unknown' => 'desconocido',
                'confirm_title' => 'Confirma este cambio exacto',
                'field' => 'Campo',
                'now' => 'Ahora',
                'after' => 'Después',
                'confirm_note' => 'Este cambio no se hace hasta que lo confirmes. La tienda revisa el pedido otra vez antes de escribir.',
                'confirm_button' => 'Confirmar la corrección de la dirección',
                'case_heading' => 'Enviado al equipo',
                'handling_team' => 'con el equipo de la tienda',
                'handling_assistant' => 'con el asistente',
                'from_you' => 'Tú',
                'from_shop' => 'Tienda',
                'case_reviewing' => 'Esperando al equipo. Te responderá aquí.',
                'sent_notice' => 'Si esos datos coinciden con un pedido, hemos enviado un código al correo electrónico del pedido.',
                'change_required' => 'Cambia al menos un campo de la dirección primero.',
                'saved_ok' => 'La tienda ha guardado la corrección de la dirección.',
                'not_made' => 'La tienda no hizo el cambio. No se ha modificado nada.',
                'checking' => 'La tienda está comprobando si se guardó el cambio. No repitas la edición; vuelve a abrir este panel para ver el resultado.',
                'case_contact_required' => 'Introduce tu correo y acepta compartir este pedido.',
                'the_order' => 'el pedido',
                'opening' => 'Abriendo tu pedido…',
                'link_expired' => 'Este enlace ha caducado. Introduce los datos de tu pedido para recibir un código.',
                'link_failed' => 'No se pudo usar este enlace. Introduce los datos de tu pedido para recibir un código.',
                'case_status_open' => 'Esperando al equipo',
                'case_status_closed' => 'El equipo ha respondido',
                'case_status_resolved' => 'El equipo ha respondido',
                'payment_on_hold' => 'En espera',
                'payment_failed' => 'Pago fallido',
            ],
            'fr' => [
                'open_button' => 'Vos commandes',
                'sign_in_prompt' => 'Connectez-vous à votre compte pour voir vos commandes.',
                'sign_in' => 'Se connecter',
                'no_orders' => 'Aucune commande au cours des 60 derniers jours.',
                'order_heading' => 'Commande %s',
                'placed' => 'Passée le',
                'placed_lower' => 'passée le',
                'payment' => 'Paiement',
                'delivery' => 'Livraison',
                'expected' => 'Prévue le',
                'checked' => 'Vérifié le %s',
                'refresh' => 'Actualiser',
                'back' => 'Retour à vos commandes',
                'track' => 'Suivre',
                'no_tracking' => 'Pas encore de numéro de suivi.',
                'label_separator' => ' : ',
                'separator' => ' · ',
                'not_available' => 'Cette commande n\'est pas disponible.',
                'too_many' => 'Trop de tentatives. Veuillez patienter quelques minutes et réessayer.',
                'trouble' => 'L\'aide aux commandes rencontre un problème. Réessayez.',
                'payment_paid' => 'Payée',
                'payment_pending' => 'Paiement en attente',
                'payment_authorized' => 'Paiement autorisé',
                'payment_partially_paid' => 'Partiellement payée',
                'payment_partially_refunded' => 'Partiellement remboursée',
                'payment_refunded' => 'Remboursée',
                'payment_voided' => 'Paiement annulé',
                'payment_expired' => 'Paiement expiré',
                'payment_cancelled' => 'Commande annulée',
                'delivery_unfulfilled' => 'Pas encore expédiée',
                'delivery_processing' => 'En préparation',
                'delivery_partly_dispatched' => 'Partiellement expédiée',
                'delivery_dispatched' => 'En cours d\'acheminement',
                'delivery_delivered' => 'Livrée',
                'delivery_closed' => 'Clôturée',
                'delivery_unknown' => 'Pas encore connue',
                'title' => 'Aide aux commandes',
                'order_reference' => 'Référence de la commande',
                'email' => 'E-mail utilisé pour la commande',
                'send_code' => 'Envoyer un code de vérification',
                'code' => 'Code de vérification',
                'verify' => 'Vérifier la commande',
                'amend_title' => 'Corriger l\'adresse de livraison',
                'amend_note' => 'Seule l\'adresse que vous confirmez est modifiée. La commande ne doit pas encore avoir été remise à la préparation.',
                'address1' => 'Adresse ligne 1',
                'address2' => 'Adresse ligne 2',
                'city' => 'Ville',
                'state' => 'Région / État',
                'postcode' => 'Code postal',
                'show_change' => 'Afficher la modification exacte',
                'case_title' => 'Parler à une personne de cette commande',
                'case_note' => 'L\'équipe de la boutique lira votre message dans sa langue et vous répondra ici dans la vôtre. Votre commande n\'est partagée que si vous acceptez.',
                'contact' => 'E-mail de contact',
                'consent' => 'J\'accepte de partager cette commande avec l\'équipe de la boutique',
                'open_case' => 'Envoyer à l\'équipe',
                'message' => 'Ajouter un message',
                'send_message' => 'Envoyer le message',
                'close' => 'Fermer l\'aide aux commandes',
                'unavailable' => 'L\'aide aux commandes est momentanément indisponible.',
                'expired_session' => 'Le code ou cette session de chat a expiré. Rouvrez le chat et réessayez.',
                'verify_again' => 'Vérifiez à nouveau la commande pour continuer.',
                'active_action' => 'Une modification est déjà en cours de vérification pour cette commande. Attendez son résultat avant d\'en essayer une autre.',
                'order_changed' => 'La commande a changé pendant que vous la consultiez. Actualisez le statut et vérifiez-la à nouveau.',
                'step_expired' => 'Cette étape a expiré. Recommencez.',
                'unavailable_shortly' => 'L\'aide aux commandes est momentanément indisponible. Réessayez dans un instant.',
                'step_failed' => 'Cette étape de la commande n\'a pas pu être terminée. Vérifiez les informations et réessayez.',
                'carrier' => 'Transporteur',
                'shipping_address' => 'Adresse de livraison : %s',
                'unknown' => 'inconnu',
                'confirm_title' => 'Confirmer cette modification exacte',
                'field' => 'Champ',
                'now' => 'Actuel',
                'after' => 'Après',
                'confirm_note' => 'Cette modification n\'est appliquée qu\'après votre confirmation. La boutique vérifie à nouveau la commande avant d\'écrire.',
                'confirm_button' => 'Confirmer la correction de l\'adresse',
                'case_heading' => 'Envoyé à l\'équipe',
                'handling_team' => 'avec l\'équipe de la boutique',
                'handling_assistant' => 'avec l\'assistant',
                'from_you' => 'Vous',
                'from_shop' => 'Boutique',
                'case_reviewing' => 'En attente de l\'équipe. Elle vous répondra ici.',
                'sent_notice' => 'Si ces informations correspondent à une commande, nous avons envoyé un code à l\'adresse e-mail associée.',
                'change_required' => 'Modifiez d\'abord au moins un champ de l\'adresse.',
                'saved_ok' => 'La boutique a enregistré la correction de l\'adresse.',
                'not_made' => 'La boutique n\'a pas effectué la modification. Rien n\'a été changé.',
                'checking' => 'La boutique vérifie si la modification a été enregistrée. Ne répétez pas la modification ; rouvrez ce panneau pour voir le résultat.',
                'case_contact_required' => 'Saisissez votre e-mail et acceptez de partager cette commande.',
                'the_order' => 'la commande',
                'opening' => 'Ouverture de votre commande…',
                'link_expired' => 'Ce lien a expiré. Saisissez les informations de votre commande pour recevoir un code.',
                'link_failed' => 'Ce lien n\'a pas pu être utilisé. Saisissez les informations de votre commande pour recevoir un code.',
                'case_status_open' => 'En attente de l\'équipe',
                'case_status_closed' => 'L\'équipe a répondu',
                'case_status_resolved' => 'L\'équipe a répondu',
                'payment_on_hold' => 'En attente',
                'payment_failed' => 'Paiement échoué',
            ],
            'it' => [
                'open_button' => 'I tuoi ordini',
                'sign_in_prompt' => 'Accedi al tuo account per vedere i tuoi ordini.',
                'sign_in' => 'Accedi',
                'no_orders' => 'Nessun ordine negli ultimi 60 giorni.',
                'order_heading' => 'Ordine %s',
                'placed' => 'Effettuato il',
                'placed_lower' => 'effettuato il',
                'payment' => 'Pagamento',
                'delivery' => 'Consegna',
                'expected' => 'Prevista il',
                'checked' => 'Controllato il %s',
                'refresh' => 'Aggiorna',
                'back' => 'Torna ai tuoi ordini',
                'track' => 'Traccia',
                'no_tracking' => 'Nessun numero di tracciamento per ora.',
                'label_separator' => ': ',
                'separator' => ' · ',
                'not_available' => 'Questo ordine non è disponibile.',
                'too_many' => 'Troppi tentativi. Attendi qualche minuto e riprova.',
                'trouble' => 'L\'assistenza ordini sta avendo problemi. Riprova.',
                'payment_paid' => 'Pagato',
                'payment_pending' => 'Pagamento in sospeso',
                'payment_authorized' => 'Pagamento autorizzato',
                'payment_partially_paid' => 'Parzialmente pagato',
                'payment_partially_refunded' => 'Parzialmente rimborsato',
                'payment_refunded' => 'Rimborsato',
                'payment_voided' => 'Pagamento annullato',
                'payment_expired' => 'Pagamento scaduto',
                'payment_cancelled' => 'Ordine annullato',
                'delivery_unfulfilled' => 'Non ancora spedito',
                'delivery_processing' => 'In preparazione',
                'delivery_partly_dispatched' => 'Parzialmente spedito',
                'delivery_dispatched' => 'In transito',
                'delivery_delivered' => 'Consegnato',
                'delivery_closed' => 'Chiuso',
                'delivery_unknown' => 'Non ancora noto',
                'title' => 'Assistenza ordini',
                'order_reference' => 'Riferimento dell\'ordine',
                'email' => 'Email usata per l\'ordine',
                'send_code' => 'Invia il codice di verifica',
                'code' => 'Codice di verifica',
                'verify' => 'Verifica l\'ordine',
                'amend_title' => 'Correggi l\'indirizzo di spedizione',
                'amend_note' => 'Viene modificato solo l\'indirizzo che confermi. L\'ordine non deve essere già stato passato alla preparazione.',
                'address1' => 'Indirizzo riga 1',
                'address2' => 'Indirizzo riga 2',
                'city' => 'Città',
                'state' => 'Provincia / regione',
                'postcode' => 'Codice postale',
                'show_change' => 'Mostra la modifica esatta',
                'case_title' => 'Parla con una persona di questo ordine',
                'case_note' => 'Il team del negozio leggerà il tuo messaggio nella sua lingua e ti risponderà qui nella tua. Il tuo ordine viene condiviso solo se accetti.',
                'contact' => 'Email di contatto',
                'consent' => 'Acconsento a condividere questo ordine con il team del negozio',
                'open_case' => 'Invia al team',
                'message' => 'Aggiungi un messaggio',
                'send_message' => 'Invia messaggio',
                'close' => 'Chiudi l\'assistenza ordini',
                'unavailable' => 'L\'assistenza ordini non è disponibile al momento.',
                'expired_session' => 'Il codice o questa sessione chat è scaduto. Riapri la chat e riprova.',
                'verify_again' => 'Verifica di nuovo l\'ordine per continuare.',
                'active_action' => 'È già in corso il controllo di una modifica per questo ordine. Attendi il risultato prima di provarne un\'altra.',
                'order_changed' => 'L\'ordine è cambiato mentre lo stavi guardando. Aggiorna lo stato e controllalo di nuovo.',
                'step_expired' => 'Questo passaggio è scaduto. Ricomincia.',
                'unavailable_shortly' => 'L\'assistenza ordini non è disponibile al momento. Riprova tra poco.',
                'step_failed' => 'Non è stato possibile completare questo passaggio dell\'ordine. Controlla i dati e riprova.',
                'carrier' => 'Corriere',
                'shipping_address' => 'Indirizzo di spedizione: %s',
                'unknown' => 'sconosciuto',
                'confirm_title' => 'Conferma questa modifica esatta',
                'field' => 'Campo',
                'now' => 'Ora',
                'after' => 'Dopo',
                'confirm_note' => 'Questa modifica non viene applicata finché non la confermi. Il negozio ricontrolla l\'ordine prima di scrivere.',
                'confirm_button' => 'Conferma la correzione dell\'indirizzo',
                'case_heading' => 'Inviato al team',
                'handling_team' => 'con il team del negozio',
                'handling_assistant' => 'con l\'assistente',
                'from_you' => 'Tu',
                'from_shop' => 'Negozio',
                'case_reviewing' => 'In attesa del team. Ti risponderà qui.',
                'sent_notice' => 'Se questi dati corrispondono a un ordine, abbiamo inviato un codice all\'email dell\'ordine.',
                'change_required' => 'Modifica prima almeno un campo dell\'indirizzo.',
                'saved_ok' => 'Il negozio ha salvato la correzione dell\'indirizzo.',
                'not_made' => 'Il negozio non ha effettuato la modifica. Non è stato cambiato nulla.',
                'checking' => 'Il negozio sta verificando se la modifica è stata salvata. Non ripetere la modifica; riapri questo pannello per vedere il risultato.',
                'case_contact_required' => 'Inserisci la tua email e accetta di condividere questo ordine.',
                'the_order' => 'l\'ordine',
                'opening' => 'Apertura del tuo ordine…',
                'link_expired' => 'Questo link è scaduto. Inserisci i dati del tuo ordine per ricevere un codice.',
                'link_failed' => 'Non è stato possibile usare questo link. Inserisci i dati del tuo ordine per ricevere un codice.',
                'case_status_open' => 'In attesa del team',
                'case_status_closed' => 'Il team ha risposto',
                'case_status_resolved' => 'Il team ha risposto',
                'payment_on_hold' => 'In attesa',
                'payment_failed' => 'Pagamento non riuscito',
            ],
        ];
        // A regional code (de-DE, fr-CA) is its language, and WordPress writes the same code
        // with an underscore (de_DE); anything else the panel does not speak falls back to
        // English, as does a language with no row here.
        $code = strtolower((string)(preg_split('/[-_]/', $language)[0] ?? ''));
        return $all[$code] ?? $all['en'];
    }

    public static function public_config(array $cfg): array
    {
        return [
            'mode' => 'guest',
            'language' => TradeGear_Assistant::language(),
            'sessionUrl' => rest_url('sd-translate/v1/assistant/session'),
            'base' => rest_url(self::ROUTE . '/assistant/orders/'),
            'amendments' => self::amendments_on($cfg),
            'strings' => self::strings(TradeGear_Assistant::language()),
        ];
    }

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
        // A status change is enqueued, not sent inline: checkout and admin saves must not wait
        // on the assistant service. A missed event is harmless; the bounded reconciliation is
        // the next step that reads the canonical state.
        add_action('woocommerce_order_status_changed', [self::class, 'status_changed'], 10, 4);
        add_action('tradegear_order_event', [self::class, 'deliver_event'], 10, 4);
        // The link is built from a cached key only; an email must never wait on the network.
        add_action('woocommerce_email_after_order_table', [self::class, 'email_link'], 20, 4);
        add_action('tradegear_order_link_refresh', [self::class, 'refresh_link_key']);
        // Follow the workspace switch without an admin visit: one hourly read of the site's
        // capabilities refreshes both the feature state and the email-link key.
        add_action('init', [self::class, 'ensure_schedule']);
        // Ask for the key when the merchant is in the admin too, so the first customer email
        // after order help is switched on already carries the link.
        add_action('admin_init', [self::class, 'warm_link_key']);
    }

    public static function ensure_schedule(): void
    {
        if (!self::credentials_ready()) { return; }
        if (wp_next_scheduled('tradegear_order_link_refresh') === false) {
            wp_schedule_event(time(), 'hourly', 'tradegear_order_link_refresh');
        }
    }

    public static function warm_link_key(): void
    {
        if (self::credentials_ready()) {
            $capabilities = get_option(self::CAPABILITIES_OPTION, null);
            $fetched = is_array($capabilities) && is_int($capabilities['fetched'] ?? null)
                ? $capabilities['fetched'] : null;
            if ($fetched === null || time() - $fetched > 10 * 60) {
                // Never a blocking HTTP call in admin_init: cron does the read.
                wp_schedule_single_event(time(), 'tradegear_order_link_refresh');
            }
        }
        if (self::configured()) { self::link_key(time()); }
    }

    public static function status_changed($orderId, $from, $to, $order): void
    {
        if (!self::configured() || !($order instanceof WC_Order)) { return; }
        $modified = $order->get_date_modified();
        $stamp = $modified instanceof WC_DateTime ? $modified->getTimestamp() : time();
        $eventId = 'woo:' . (int)$orderId . ':' . (string)$to . ':' . (int)$stamp;
        $occurred = gmdate(DATE_ATOM, (int)$stamp);
        if (function_exists('wp_schedule_single_event')) {
            wp_schedule_single_event(time() + 5, 'tradegear_order_event',
                [(int)$orderId, (string)$to, $eventId, $occurred]);
        }
    }

    public static function deliver_event($orderId, $kind, $eventId, $occurred): void
    {
        if (!self::configured() || !function_exists('wc_get_order')) { return; }
        $order = wc_get_order((int)$orderId);
        if (!($order instanceof WC_Order)) { return; }
        self::call('commerce/events', [
            'eventId' => (string)$eventId, 'orderId' => (string)$order->get_id(),
            'kind' => (string)$kind, 'occurredAt' => (string)$occurred,
            'order' => self::snapshot($order),
        ]);
    }

    public static function routes(): void
    {
        $routes = [
            'start' => 'order_start', 'verify' => 'order_verify', 'summary' => 'order_summary',
            'amend' => 'order_amend', 'confirm' => 'order_confirm',
            'case-offer' => 'case_offer', 'case-accept' => 'case_accept',
            'case-status' => 'case_status', 'case-message' => 'case_message',
            'link' => 'order_link',
        ];
        foreach ($routes as $path => $method) {
            register_rest_route(self::ROUTE, '/assistant/orders/' . $path, [
                'methods' => 'POST',
                'callback' => [self::class, $method],
                'permission_callback' => [self::class, 'permission'],
            ]);
        }
    }

    public static function permission($request)
    {
        if (!self::configured()) {
            return new WP_Error('orders_off', __('Order help is not available.', 'tradegear'), ['status' => 503]);
        }
        return TradeGear_Assistant::permission($request);
    }

    /** The visitor's signed cookie and CSRF, the same proof the chat transport uses. */
    private static function session($request): string
    {
        $visitor = TradeGear_Assistant::visitor();
        if ($visitor === '' || !hash_equals(TradeGear_Assistant::csrf($visitor),
                (string)$request->get_header('x-sd-assistant-csrf'))) {
            return '';
        }
        return $visitor;
    }

    private static function limited(string $visitor, int $limit = 10, string $scope = 'orders'): bool
    {
        // One counter per action: a visitor who verifies an order must still be able to open a
        // case afterwards. Sharing one low counter made the later action look like abuse.
        return TradeGear_Assistant::rate_limit('orders-' . $scope . ':' . $visitor, $limit)
            && TradeGear_Assistant::rate_limit('orders-' . $scope . '-ip:'
                . sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? 'unknown')), $limit * 4);
    }

    private static function response(array $body, int $status = 200)
    {
        return new WP_REST_Response($body, $status, [
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    // ---- order journey ------------------------------------------------------------------

    public static function order_start($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'start')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $locator = is_array($body) && is_string($body['locator'] ?? null) ? trim($body['locator']) : '';
        $email = is_array($body) && is_string($body['email'] ?? null) ? trim($body['email']) : '';
        $language = is_array($body) && is_string($body['language'] ?? null) ? $body['language'] : 'en';
        if ($locator === '' || mb_strlen($locator) > 120 || $email === '' || mb_strlen($email) > 254
            || !is_email($email) || !TradeGear_Config::valid_language($language)) {
            return self::response(['error' => __('Check the order reference and email.', 'tradegear')], 400);
        }
        $order = self::find_order($locator);
        // The snapshot is evidence, not authority. If no exact order is found, Spring still
        // returns the same acknowledgement and this site learns nothing from the difference.
        if ($order instanceof WC_Order) { self::submit_snapshot($order); }
        [$status, $answer] = self::call('commerce/verifications', [
            'sessionId' => $visitor, 'locator' => $locator, 'email' => $email, 'language' => $language,
        ]);
        return self::respond($status, $answer);
    }

    /**
     * The cached signing key, or null when there is no usable one. A missing or stale key
     * asks cron for a refresh without making the caller wait; the caller simply omits the link.
     */
    public static function link_key(int $now): ?array
    {
        $saved = get_option(self::LINK_OPTION, null);
        $fetched = is_array($saved) && is_int($saved['fetched'] ?? null) ? $saved['fetched'] : null;
        $valid = is_array($saved) && $fetched !== null
            && is_string($saved['key'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $saved['key']) === 1
            && is_int($saved['days'] ?? null) && $saved['days'] >= 1 && $saved['days'] <= 60
            && $now - $fetched <= 7 * 86400;
        if (($fetched === null || $now - $fetched > 12 * 3600)
            && wp_next_scheduled('tradegear_order_link_refresh') === false) {
            // Scheduled for now: the next cron pass fetches the key before the next email.
            wp_schedule_single_event($now, 'tradegear_order_link_refresh');
        }
        return $valid ? $saved : null;
    }

    /** Cron: read the site capabilities and cache the email-link key, or forget it. */
    public static function refresh_link_key(): void
    {
        // The credential check, not the feature check: this is how a connection-code site
        // learns whether the workspace has order help on.
        if (!self::credentials_ready()) { return; }
        [$status, $body] = self::call('commerce/capabilities', null, 'GET');
        if ($status === 200) {
            update_option(self::CAPABILITIES_OPTION, [
                'lookup' => ($body['lookup'] ?? null) === true,
                'amendments' => ($body['amendments'] ?? null) === true,
                'fetched' => time(),
            ], false);
        } elseif (in_array($status, [401, 403, 404], true)) {
            // The credential or the site is gone: order help is off, not merely unavailable.
            update_option(self::CAPABILITIES_OPTION,
                ['lookup' => false, 'amendments' => false, 'fetched' => time()], false);
            delete_option(self::LINK_OPTION);
            return;
        } else {
            return; // A transient failure never turns order help off or invalidates a key.
        }
        $link = is_array($body['orderLink'] ?? null) ? $body['orderLink'] : null;
        $key = is_string($link['key'] ?? null) ? $link['key'] : '';
        $days = $link['days'] ?? null;
        if (preg_match('/^[0-9a-f]{64}$/D', $key) === 1 && is_int($days) && $days >= 1 && $days <= 60) {
            update_option(self::LINK_OPTION,
                ['key' => $key, 'days' => $days, 'fetched' => time()], false);
            return;
        }
        // Links are not allowed for this site (any more): stop printing them.
        delete_option(self::LINK_OPTION);
    }

    /** The pinned token format. The service verifies it; this site only signs it. */
    public static function link_token(string $orderId, int $expires, string $key): string
    {
        $encoded = rtrim(strtr(base64_encode($orderId), '+/', '-_'), '=');
        $mac = hash_hmac('sha256', "order-link\nv1\n" . $orderId . "\n" . $expires, $key);
        return 'v1.' . $encoded . '.' . $expires . '.' . $mac;
    }

    /**
     * Adds the link to a customer email. This runs while an email is being sent, so it reads
     * only a cached key and never contacts the assistant service.
     */
    public static function email_link($order, $sent_to_admin, $plain_text, $email = null): void
    {
        if (!empty($sent_to_admin) || !self::configured() || !($order instanceof WC_Order)) { return; }
        $emailId = is_object($email) && isset($email->id) && is_string($email->id) ? $email->id : '';
        $allowed = apply_filters('tradegear_order_link_emails', ['customer_processing_order',
            'customer_completed_order', 'customer_on_hold_order', 'customer_invoice',
            'customer_note', 'customer_refunded_order', 'customer_partially_refunded_order']);
        if (!is_array($allowed) || !in_array($emailId, $allowed, true)) { return; }
        $now = time();
        $key = self::link_key($now);
        if ($key === null) { return; }
        $expires = $now + ((int)$key['days'] * 86400);
        // The token goes in the fragment: it never reaches web-server logs or link scanners.
        $url = home_url('/') . '#tradegear-order=' . self::link_token((string)$order->get_id(), $expires, $key['key']);
        if ($plain_text) {
            echo "\n" . esc_html__('Questions about this order? Ask here:', 'tradegear') . ' ' . esc_url_raw($url) . "\n";
            return;
        }
        echo '<p class="tradegear-order-link"><a href="' . esc_url($url) . '">'
            . esc_html__('Ask about this order', 'tradegear') . "</a></p>\n";
    }

    /**
     * Opens the order panel from an emailed link. The service decides whether the token is
     * valid; this site only replays a fresh snapshot so the answer is current. The reply never
     * depends on whether an order with that id exists here.
     */
    public static function order_link($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'link')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $token = is_array($body) && is_string($body['token'] ?? null) ? $body['token'] : '';
        $language = is_array($body) && is_string($body['language'] ?? null) ? $body['language'] : 'en';
        if (!preg_match('/^v1\.[A-Za-z0-9_-]{1,270}\.[0-9]{1,12}\.[0-9a-f]{64}$/D', $token)
            || !TradeGear_Config::valid_language($language)) {
            return self::response(['error' => __('This link is not valid. Enter your order details to get a code.', 'tradegear')], 400);
        }
        $parts = explode('.', $token);
        $id = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $order = is_string($id) && $id !== '' && ctype_digit($id) && function_exists('wc_get_order')
            ? wc_get_order((int)$id) : null;
        // Evidence, not authority: a missing order is not reported back to the browser.
        if ($order instanceof WC_Order) { self::submit_snapshot($order); }
        [$status, $answer] = self::call('commerce/grants/email-link', [
            'sessionId' => $visitor, 'token' => $token, 'language' => $language,
        ]);
        return self::respond($status, $answer);
    }

    public static function order_verify($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'verify')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $challenge = is_array($body) && is_string($body['challenge'] ?? null) ? trim($body['challenge']) : '';
        $code = is_array($body) && is_string($body['code'] ?? null) ? trim($body['code']) : '';
        if ($challenge === '' || strlen($challenge) > 200 || !preg_match('/^[0-9]{4,10}$/D', $code)) {
            return self::response(['error' => __('Check the verification code.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('commerce/verifications/' . rawurlencode($challenge) . '/verify', [
            'sessionId' => $visitor, 'code' => $code,
        ]);
        return self::respond($status, $answer);
    }

    public static function order_summary($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        $body = $request->get_json_params();
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        $orderId = is_array($body) && is_string($body['orderId'] ?? null) ? trim($body['orderId']) : '';
        if ($grant === '' || $orderId === '') { return self::response(['error' => __('Verify the order again.', 'tradegear')], 400); }
        $order = function_exists('wc_get_order') ? wc_get_order((int)$orderId) : null;
        if ($order instanceof WC_Order) { self::submit_snapshot($order); }
        [$status, $answer] = self::call('commerce/orders/' . rawurlencode($grant) . '/summary',
            ['sessionId' => $visitor]);
        return self::respond($status, $answer);
    }

    public static function order_amend($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'amend')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        $orderId = is_array($body) && is_string($body['orderId'] ?? null) ? trim($body['orderId']) : '';
        $fields = is_array($body) && is_array($body['fields'] ?? null) ? $body['fields'] : null;
        if ($grant === '' || $orderId === '' || !is_array($fields)) {
            return self::response(['error' => __('Choose an address to correct.', 'tradegear')], 400);
        }
        $order = function_exists('wc_get_order') ? wc_get_order((int)$orderId) : null;
        if ($order instanceof WC_Order) { self::submit_snapshot($order); }
        [$status, $answer] = self::call('commerce/orders/' . rawurlencode($grant) . '/amendments', [
            'sessionId' => $visitor, 'fields' => $fields,
        ]);
        return self::respond($status, $answer);
    }

    public static function order_confirm($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'confirm')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $proposal = is_array($body) && is_string($body['proposal'] ?? null) ? trim($body['proposal']) : '';
        $token = is_array($body) && is_string($body['confirmation'] ?? null) ? $body['confirmation'] : '';
        $key = is_array($body) && is_string($body['idempotencyKey'] ?? null) ? trim($body['idempotencyKey']) : '';
        if ($proposal === '' || $token === '' || !preg_match('/^[a-zA-Z0-9_-]{8,128}$/D', $key)) {
            return self::response(['error' => __('Confirm the exact change shown to you.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('commerce/amendments/' . rawurlencode($proposal) . '/confirm', [
            'sessionId' => $visitor, 'confirmation' => $token, 'idempotencyKey' => $key,
        ]);
        if ($status === 200 && in_array($answer['status'] ?? '', ['executing', 'outcome_unknown'], true)) {
            $answer = self::execute($proposal);
        }
        return self::respond($status, $answer);
    }

    // ---- case journey -------------------------------------------------------------------

    public static function case_offer($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 3, 'case')) { return self::response(['error' => __('Please wait before asking again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $subject = is_array($body) && is_string($body['subject'] ?? null) ? trim($body['subject']) : '';
        $issue = is_array($body) && is_string($body['issue'] ?? null) ? trim($body['issue']) : '';
        $language = is_array($body) && is_string($body['language'] ?? null) ? $body['language'] : 'en';
        $transcript = is_array($body) && is_array($body['transcript'] ?? null) ? $body['transcript'] : [];
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        $reference = is_array($body) && is_string($body['orderReference'] ?? null) ? trim($body['orderReference']) : '';
        if ($subject === '' || $issue === '' || mb_strlen($subject) > 200 || mb_strlen($issue) > 8000
            || strlen($grant) > 200 || strlen($reference) > 200
            || !TradeGear_Config::valid_language($language)) {
            return self::response(['error' => __('Describe the problem first.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('support/offers', array_filter([
            'sessionId' => $visitor, 'conversationId' => hash('sha256', $visitor),
            'subject' => $subject, 'issue' => $issue, 'language' => $language,
            'transcript' => array_slice(array_values($transcript), -12),
            'grant' => $grant ?: null,
            'orderReference' => $reference ?: null,
        ], static fn($value) => $value !== null));
        return self::respond($status, $answer);
    }

    public static function case_accept($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        $body = $request->get_json_params();
        $offer = is_array($body) && is_string($body['offer'] ?? null) ? trim($body['offer']) : '';
        $contact = is_array($body) && is_string($body['contact'] ?? null) ? trim($body['contact']) : '';
        $consent = is_array($body) && ($body['consent'] ?? false) === true;
        $key = is_array($body) && is_string($body['idempotencyKey'] ?? null) ? trim($body['idempotencyKey']) : '';
        if ($offer === '' || !is_email($contact) || !$consent || !preg_match('/^[a-zA-Z0-9_-]{8,128}$/D', $key)) {
            return self::response(['error' => __('Enter your email and agree to share this order.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('support/offers/' . rawurlencode($offer) . '/accept', [
            'sessionId' => $visitor, 'contact' => $contact, 'consent' => true, 'idempotencyKey' => $key,
        ]);
        return self::respond($status, $answer);
    }

    public static function case_status($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        $body = $request->get_json_params();
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        if ($grant === '') { return self::response(['error' => __('Reopen this message from your confirmation.', 'tradegear')], 400); }
        [$status, $answer] = self::call('support/cases/' . rawurlencode($grant) . '/status', ['sessionId' => $visitor]);
        return self::respond($status, $answer);
    }

    public static function case_message($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'case-message')) { return self::response(['error' => __('Please wait before sending again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        $message = is_array($body) && is_string($body['message'] ?? null) ? trim($body['message']) : '';
        $key = is_array($body) && is_string($body['idempotencyKey'] ?? null) ? trim($body['idempotencyKey']) : '';
        if ($grant === '' || $message === '' || mb_strlen($message) > 8000
            || !preg_match('/^[a-zA-Z0-9_-]{8,128}$/D', $key)) {
            return self::response(['error' => __('Write a message first.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('support/cases/' . rawurlencode($grant) . '/messages', [
            'sessionId' => $visitor, 'message' => $message, 'idempotencyKey' => $key,
        ]);
        return self::respond($status, $answer);
    }

    // ---- Woo adapter --------------------------------------------------------------------

    private static function find_order(string $locator): ?WC_Order
    {
        if (!function_exists('wc_get_order') || !class_exists('WC_Order')) { return null; }
        $locator = trim($locator);
        if ($locator === '') { return null; }
        if (ctype_digit($locator)) {
            $order = wc_get_order((int)$locator);
            if ($order instanceof WC_Order) { return $order; }
        }
        if (!function_exists('wc_get_orders')) { return null; }
        // Common custom order-number plugins store the displayed reference in their own meta.
        // The search below also finds it where Woo indexes the number; these keys cover the
        // installations where it does not. The exact number comparison is still required.
        foreach (['_order_number', '_order_number_formatted', '_alg_wc_custom_order_number',
                  '_wc_custom_order_number', '_wcj_custom_order_number'] as $meta) {
            $byMeta = wc_get_orders([
                'limit' => 2, 'return' => 'objects',
                'meta_query' => [['key' => $meta, 'value' => $locator, 'compare' => '=']],
            ]);
            if (is_array($byMeta)) {
                foreach ($byMeta as $order) {
                    if ($order instanceof WC_Order
                        && strcasecmp(trim((string)$order->get_order_number()), $locator) === 0) {
                        return $order;
                    }
                }
            }
        }
        $orders = wc_get_orders([
            'limit' => 50, 'search' => $locator, 'return' => 'objects',
            'orderby' => 'date', 'order' => 'DESC',
        ]);
        if (!is_array($orders)) { return null; }
        foreach ($orders as $order) {
            if ($order instanceof WC_Order && strcasecmp(trim((string)$order->get_order_number()), $locator) === 0) {
                return $order;
            }
        }
        return null;
    }

    /** The native read. Nothing here is inferred from a status word alone. */
    private static function snapshot(WC_Order $order): array
    {
        $status = (string)$order->get_status();
        $fulfilment = 'unknown';
        if (in_array($status, ['pending', 'on-hold'], true)) { $fulfilment = 'unfulfilled'; }
        elseif ($status === 'processing') { $fulfilment = 'processing'; } // not proof the address is still open
        elseif ($status === 'completed') { $fulfilment = 'fulfilled'; }
        elseif (in_array($status, ['cancelled', 'refunded', 'failed'], true)) { $fulfilment = 'closed'; }

        $tracking = [];
        $dispatched = null;
        $delivered = null;
        $items = $order->get_meta('_wc_shipment_tracking_items', true);
        if (is_array($items)) {
            foreach ($items as $item) {
                if (!is_array($item)) { continue; }
                $shipped = self::iso($item['date_shipped'] ?? null);
                $arrived = self::iso($item['date_delivered'] ?? null);
                if ($shipped !== null) { $dispatched = $dispatched ?? $shipped; }
                if ($arrived !== null) { $delivered = $arrived; }
                $tracking[] = [
                    'carrier' => (string)($item['tracking_provider'] ?? ''),
                    'number' => (string)($item['tracking_number'] ?? ''),
                    'url' => (string)($item['tracking_link'] ?? ''),
                    'updatedAt' => $shipped,
                ];
            }
        }
        $handedOff = self::iso($order->get_meta('_tradegear_handoff_at', true));
        if ($dispatched !== null || $delivered !== null) { $fulfilment = 'dispatched'; }

        $name = trim(((string)$order->get_shipping_first_name()) . ' ' . ((string)$order->get_shipping_last_name()));
        if ($name === '') { $name = trim(((string)$order->get_billing_first_name()) . ' ' . ((string)$order->get_billing_last_name())); }
        $modified = $order->get_date_modified();
        $version = $modified ? $modified->date(DATE_ATOM) : (string)$order->get_id();
        return [
            'orderId' => (string)$order->get_id(),
            'reference' => (string)$order->get_order_number(),
            'email' => (string)$order->get_billing_email(),
            'provider' => 'woo',
            'status' => $status,
            'fulfilment' => $fulfilment,
            'handedOffAt' => $handedOff,
            'dispatchedAt' => $dispatched,
            'deliveredAt' => $delivered,
            'tracking' => $tracking,
            'shippingAddress' => [
                'name' => $name,
                'address1' => (string)$order->get_shipping_address_1(),
                'address2' => (string)$order->get_shipping_address_2(),
                'city' => (string)$order->get_shipping_city(),
                'state' => (string)$order->get_shipping_state(),
                'postcode' => (string)$order->get_shipping_postcode(),
                'country' => (string)$order->get_shipping_country(),
            ],
            'providerVersion' => $version,
        ];
    }

    private static function submit_snapshot(WC_Order $order): bool
    {
        [$status] = self::call('commerce/orders/snapshot', ['order' => self::snapshot($order)]);
        return $status === 200;
    }

    private static function sameAddress(array $before, array $current): bool
    {
        foreach (['name', 'address1', 'address2', 'city', 'state', 'postcode', 'country'] as $field) {
            if (strcasecmp(trim((string)($before[$field] ?? '')), trim((string)($current[$field] ?? ''))) !== 0) {
                return false;
            }
        }
        return true;
    }

    private static function iso($value): ?string
    {
        if ($value === null || $value === '' || $value === false) { return null; }
        if ($value instanceof WC_DateTime) { return $value->date(DATE_ATOM); }
        if (is_numeric($value)) { return gmdate(DATE_ATOM, (int)$value); }
        $time = strtotime((string)$value);
        return $time === false ? null : gmdate(DATE_ATOM, $time);
    }

    // ---- execution journal --------------------------------------------------------------

    /**
     * Applies the exact confirmed patch once. The option row is the durable claim: a PHP
     * restart or a repeated request finds it and does not write again. A write that cannot be
     * read back is reported as unknown, never as a success and never retried blindly.
     */
    private static function execute(string $actionId): array
    {
        [$status, $action] = self::call('commerce/amendments/' . rawurlencode($actionId), null, 'GET');
        if ($status !== 200) { return $action; }
        if (in_array($action['status'] ?? '', ['succeeded', 'failed', 'rejected', 'expired'], true)) { return $action; }
        $patch = is_array($action['patch'] ?? null) ? $action['patch'] : [];
        $orderId = (int)($action['orderId'] ?? 0);
        if ($orderId < 1 || !$patch) { return $action; }

        $journal = 'tradegear_order_exec_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $actionId);
        if (get_option($journal, null) !== null) {
            // A previous request claimed the write. Its outcome may be unknown because PHP
            // stopped after the claim; read the order back and let Spring reconcile. Never
            // apply the patch again here.
            $existing = function_exists('wc_get_order') ? wc_get_order($orderId) : null;
            if ($existing instanceof WC_Order) { self::submit_snapshot($existing); }
            [$reconciled, $answer] = self::call('commerce/amendments/' . rawurlencode($actionId) . '/reconcile', []);
            return $reconciled === 200 ? $answer : self::status($actionId);
        }
        if (!add_option($journal, 'executing', '', false)) {
            // Another request won the claim between the read and the add; its result is authoritative.
            return self::status($actionId);
        }

        $order = function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        if (!($order instanceof WC_Order)) {
            update_option($journal, 'unknown', false);
            self::report($actionId, 'unknown', null, 'The order could not be read before the change');
            return self::status($actionId);
        }
        $current = self::snapshot($order);
        if (!in_array($current['fulfilment'], ['unfulfilled'], true)
            || $current['handedOffAt'] !== null || $current['dispatchedAt'] !== null || $current['deliveredAt'] !== null) {
            update_option($journal, 'failed', false);
            self::report($actionId, 'failed', null, 'The order is no longer open for an address correction');
            return self::status($actionId);
        }
        // The preview is only valid for the address it showed. If the merchant (or another
        // request) has corrected the address since then, this proposal must not overwrite it.
        $before = is_array($action['before'] ?? null) ? $action['before'] : [];
        if ($before && !self::sameAddress($before, $current['shippingAddress'])) {
            update_option($journal, 'failed', false);
            self::report($actionId, 'failed', null, 'The order address changed after the preview');
            return self::status($actionId);
        }
        try {
            if (isset($patch['name'])) {
                $parts = preg_split('/\s+/', trim((string)$patch['name']), 2);
                $order->set_shipping_first_name((string)($parts[0] ?? ''));
                $order->set_shipping_last_name((string)($parts[1] ?? ''));
            }
            if (isset($patch['address1'])) { $order->set_shipping_address_1((string)$patch['address1']); }
            if (isset($patch['address2'])) { $order->set_shipping_address_2((string)$patch['address2']); }
            if (isset($patch['city'])) { $order->set_shipping_city((string)$patch['city']); }
            if (isset($patch['state'])) { $order->set_shipping_state((string)$patch['state']); }
            if (isset($patch['postcode'])) { $order->set_shipping_postcode((string)$patch['postcode']); }
            $order->save();
        } catch (\Throwable $failed) {
            update_option($journal, 'unknown', false);
            self::report($actionId, 'unknown', null, 'The shop did not confirm whether the change was saved');
            return self::status($actionId);
        }
        $readback = function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        if (!($readback instanceof WC_Order)) {
            update_option($journal, 'unknown', false);
            self::report($actionId, 'unknown', null, 'The change could not be read back');
            return self::status($actionId);
        }
        self::submit_snapshot($readback);
        $after = self::snapshot($readback);
        $applied = true;
        foreach ($patch as $field => $value) {
            if ($field === 'name') {
                $applied = $applied && strcasecmp(trim((string)$after['shippingAddress']['name']), trim((string)$value)) === 0;
            } elseif (($after['shippingAddress'][$field] ?? null) === null
                || strcasecmp(trim((string)$after['shippingAddress'][$field]), trim((string)$value)) !== 0) {
                $applied = false;
            }
        }
        $outcome = $applied ? 'succeeded' : 'unknown';
        update_option($journal, $outcome, false);
        $receipt = 'woo-order-' . $orderId . '-' . ($after['providerVersion'] ?? '');
        self::report($actionId, $outcome, $applied ? $receipt : null,
            $applied ? null : 'The saved order does not show every requested address field');
        return self::status($actionId);
    }

    private static function report(string $actionId, string $outcome, ?string $receipt, ?string $detail): void
    {
        self::call('commerce/executions', array_filter([
            'actionId' => $actionId, 'outcome' => $outcome,
            'receipt' => $receipt, 'detail' => $detail,
        ], static fn($value) => $value !== null));
    }

    private static function status(string $actionId): array
    {
        [$status, $answer] = self::call('commerce/amendments/' . rawurlencode($actionId), null, 'GET');
        return $status === 200 ? $answer : ['status' => 'outcome_unknown', 'failure' => 'The shop is still checking'];
    }

    // ---- transport ----------------------------------------------------------------------

    /**
     * The plugin's server-to-server call to Spring. It uses the commerce credential minted at
     * pairing, never the chat/sync key, and only ever the configured assistant URL.
     */
    private static function call(string $suffix, ?array $payload = null, string $method = 'POST'): array
    {
        $cfg = TradeGear_Assistant::config();
        // Credentials, not the feature switch: the capabilities read itself must work while the
        // workspace has order help off (or before this site has heard from it at all).
        if (!self::credentials_ready($cfg)) { return [503, ['error' => __('Order help is not available.', 'tradegear')]]; }
        $url = rtrim((string)$cfg['api_url'], '/') . '/site/v1/' . $suffix;
        $args = [
            'method' => $method, 'timeout' => 20, 'redirection' => 0, 'sslverify' => true,
            'limit_response_size' => 100000,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . (string)$cfg['commerce_key'],
                'X-Site-Id' => (string)$cfg['site_id'],
            ],
        ];
        if ($payload !== null) { $args['body'] = wp_json_encode($payload); }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) { return [503, ['error' => __('The shop could not reach the order service.', 'tradegear')]]; }
        $status = (int)wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        return [$status, is_array($body) ? $body : []];
    }

    /** Do not forward a raw provider/database body; only the statuses the UI knows. */
    private static function respond(int $status, array $body)
    {
        $allowed = [200, 400, 403, 404, 409, 410, 429, 503];
        if (!in_array($status, $allowed, true)) {
            return self::response(['error' => __('Order help is temporarily unavailable.', 'tradegear')], 503);
        }
        if (!isset($body['error']) && in_array($status, [400, 403, 404, 409, 410, 429, 503], true)) {
            $body = ['error' => __('That order step could not be completed.', 'tradegear')] + $body;
        }
        return self::response($body, $status);
    }

    // ---- rendered panel -----------------------------------------------------------------

    public static function render_panel(string $language): void
    {
        $config = self::public_config(TradeGear_Assistant::config());
        $config['language'] = $language;
        $config['strings'] = self::strings($language);
        ?>
        <div id="sd-order-help" class="sd-orders notranslate" translate="no" data-sd-notranslate data-config="<?php echo esc_attr(wp_json_encode($config)); ?>"></div>
        <?php
    }
}
