<?php

namespace App\Support;

use App\Mail\AlertMail;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * "Something happened" alerts: a notification in the app plus an email.
 *
 * The team wants to hear about every action on the platform, so new actions should call
 * Alerts::admins(). An alert must never break the action that caused it, so failures are
 * only reported.
 */
class Alerts
{
    /** event => [notification type, [en, fr, ar]] */
    private const TITLES = [
        'seller_signup'     => ['system', ['New seller account', 'Nouveau compte vendeur', 'حساب بائع جديد']],
        'customer_signup'   => ['system', ['New customer account', 'Nouveau compte client', 'حساب عميل جديد']],
        'store_created'     => ['system', ['New store waiting for verification', 'Nouvelle boutique à vérifier', 'متجر جديد ينتظر التحقق']],
        'store_updated'     => ['system', ['A seller changed their store', 'Un vendeur a modifié sa boutique', 'قام بائع بتعديل متجره']],
        'product_submitted' => ['product', ['Product waiting for your approval', 'Produit en attente de validation', 'منتج ينتظر موافقتك']],
        'product_deleted'   => ['product', ['A seller deleted a product', 'Un vendeur a supprimé un produit', 'قام بائع بحذف منتج']],
        'order_new'         => ['order', ['New order', 'Nouvelle commande', 'طلب جديد']],
        'order_status'      => ['order', ['A seller updated an order', 'Un vendeur a mis à jour une commande', 'قام بائع بتحديث طلب']],
        'order_cancelled'   => ['order', ['A customer cancelled an order', 'Un client a annulé une commande', 'ألغى عميل طلبا']],
        'review_new'        => ['product', ['New review', 'Nouvel avis', 'تقييم جديد']],
        'support_ticket'    => ['support', ['New support request', 'Nouvelle demande d\'assistance', 'طلب دعم جديد']],
        // to sellers
        'product_approved'  => ['product', ['Your product is now online', 'Votre produit est en ligne', 'منتجك متاح الآن في المتجر']],
        'product_rejected'  => ['product', ['Your product was not accepted', 'Votre produit n\'a pas été accepté', 'لم يتم قبول منتجك']],
    ];

    /** Which permission makes a supervisor hear about an event */
    private const AUDIENCE = [
        'seller_signup' => 'users.view', 'customer_signup' => 'users.view',
        'store_created' => 'sellers.view', 'store_updated' => 'sellers.view',
        'product_submitted' => 'products.view', 'product_deleted' => 'products.view',
        'order_new' => 'orders.view', 'order_status' => 'orders.view', 'order_cancelled' => 'orders.view',
        'review_new' => 'reviews.manage', 'support_ticket' => 'support.view',
    ];

    public static function title(string $event, ?string $locale): string
    {
        [$en, $fr, $ar] = self::TITLES[$event][1];

        return match ($locale) {
            'fr' => $fr,
            'ar' => $ar,
            default => $en,
        };
    }

    /**
     * @param  array<int,string|null>  $details  short facts, e.g. name, email, amount
     * @param  bool  $email  false when a more detailed email already goes out for this event
     */
    public static function admins(string $event, array $details, string $link, bool $email = true): void
    {
        $details = array_values(array_filter($details, fn ($d) => $d !== null && $d !== ''));

        try {
            $team = Permissions::team(self::AUDIENCE[$event]);

            foreach ($team as $admin) {
                Notification::send(
                    $admin->id,
                    self::TITLES[$event][0],
                    self::title($event, $admin->locale),
                    implode(' · ', $details),
                    $link,
                );
            }

            if ($email) {
                $locale = $team->firstWhere('role', 'admin')->locale ?? 'ar';
                Mail::to(AdminNotifier::email())->send(new AlertMail(self::title($event, $locale), $details, $link, $locale));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function user(User $user, string $event, array $details, string $link): void
    {
        try {
            $title = self::title($event, $user->locale);
            Notification::send($user->id, self::TITLES[$event][0], $title, implode(' · ', $details), $link);
            Mail::to($user->email)->send(new AlertMail($title, $details, $link, $user->locale ?? 'en'));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
