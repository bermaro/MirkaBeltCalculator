<?php

namespace MirkaBeltCalculator\Listeners;

use Plenty\Modules\Basket\Events\BasketItem\AfterBasketItemRemove;
use Plenty\Modules\Frontend\Session\Storage\Contracts\FrontendSessionStorageFactoryContract;
use Plenty\Plugin\Log\Loggable;
use MirkaBeltCalculator\Configs\PluginConfig;
use MirkaBeltCalculator\Services\WarenkorbLeser;

/**
 * BasketItemRemoveListener (NEU v1.6.10, 22.12.2026)
 *
 * ZWECK:
 *   Nimmt der Kunde ein konfiguriertes Band wieder aus dem Warenkorb, wird
 *   der zugehoerige Sitzungs-Zettel als "entfernt" MARKIERT.
 *
 * ANLASS: Auftrag 332849 (22.12.2026)
 *   Der Kunde legte nacheinander P120, P220 und P80 in den Warenkorb.
 *   Bestellt wurden nur zwei Positionen. P120 und P220 kosten genau gleich
 *   viel (104,53 EUR brutto). Weil der Zettel des nicht bestellten Bandes
 *   liegen blieb, gab es fuer EINE Position ZWEI passende Baender - die
 *   Zuordnung war nicht eindeutig und die Position blieb leer.
 *
 * WARUM NUR MARKIEREN UND NICHT LOESCHEN:
 *   Es ist nicht belegt, ob Plenty den Warenkorb beim Bestellen oder beim
 *   Zusammenfuehren nach dem Login ebenfalls ueber dieses Ereignis leert.
 *   Wuerden wir loeschen, koennten dabei gueltige Banddaten verloren gehen.
 *   Mit der Markierung kann der OrderRenameListener im Zweifel weiterhin
 *   ALLE Zettel ansehen - es wird also nie schlechter als vorher.
 *
 * WAS DIESER LISTENER NICHT TUT:
 *   Er aendert weder Warenkorb noch Preis noch Auftrag und greift nicht auf
 *   die Datenbank zu. Fehler werden abgefangen und stoeren den Kunden nie.
 */
class BasketItemRemoveListener
{
    use Loggable;

    /** Feste Log-Kennung wie in allen Mirka-Listenern (ein Filter zeigt alles). */
    const LOG_KENNUNG = 'MirkaBeltCalculator::MIRKA';

    /**
     * Wird aufgerufen, nachdem ein Artikel aus dem Warenkorb entfernt wurde.
     */
    public function handle(AfterBasketItemRemove $event)
    {
        try {
            $felder       = $this->modellAlsFelder($event->getBasketItem());
            $basketItemId = isset($felder['id']) ? (int) $felder['id'] : 0;
            $variationId  = isset($felder['variationId']) ? (int) $felder['variationId'] : 0;

            // Fremdartikel -> still zurueck (das Log bleibt sauber).
            /** @var PluginConfig $config */
            $config = pluginApp(PluginConfig::class);
            if ($variationId > 0 && !$config->isHandledVariation($variationId)) {
                return;
            }

            // NEU v1.6.11: Festhalten, was danach noch im Warenkorb liegt.
            if ($variationId > 0) {
                $this->protokolliereKorb($config);
            }

            /** @var FrontendSessionStorageFactoryContract $sessionFactory */
            $sessionFactory = pluginApp(FrontendSessionStorageFactoryContract::class);
            $ablage = $sessionFactory->getPlugin();

            $roh   = (string) $ablage->getValue('mirkaKonfigListe');
            $liste = ($roh !== '') ? json_decode($roh, true) : [];
            if (!is_array($liste) || count($liste) === 0) {
                return; // Keine Zettel vorhanden -> nichts zu tun.
            }

            // Zettel ueber die eindeutige Warenkorb-Positionsnummer suchen.
            // Kein Rueckfall auf Preis oder Reihenfolge - es wird nichts geraten.
            $markiert = 0;
            if ($basketItemId > 0) {
                foreach ($liste as $i => $zettel) {
                    if (is_array($zettel)
                        && isset($zettel['basketItemId'])
                        && (int) $zettel['basketItemId'] === $basketItemId) {
                        $liste[$i]['entfernt'] = time();
                        $markiert++;
                    }
                }
            }

            if ($markiert > 0) {
                $ablage->setValue('mirkaKonfigListe', json_encode($liste));
                $this->getLogger(self::LOG_KENNUNG)->error(
                    '[MIRKA-KURZ] ENTFERNT (keine Fehlermeldung) | Band aus dem Warenkorb genommen'
                    . ' | basketItemId=' . $basketItemId
                    . ' | markierte Zettel=' . $markiert
                    . ' | Session-Zettel=' . count($liste)
                );
            } elseif ($variationId > 0) {
                // Sicher unser Artikel, aber kein passender Zettel: melden,
                // damit man es bei einer spaeteren Rueckfrage nachlesen kann.
                $this->getLogger(self::LOG_KENNUNG)->error(
                    '[MIRKA-KURZ] ENTFERNT (keine Fehlermeldung) | kein Zettel zu dieser'
                    . ' Warenkorb-Position gefunden | basketItemId=' . $basketItemId
                    . ' | Session-Zettel=' . count($liste)
                );
            }
        } catch (\Throwable $t) {
            // Darf das Entfernen aus dem Warenkorb NIEMALS stoeren.
            $this->getLogger(self::LOG_KENNUNG)->error(
                '[MIRKA-PROBLEM] BasketItemRemoveListener Exception: ' . $t->getMessage(),
                ['message' => $t->getMessage(), 'file' => $t->getFile(), 'line' => $t->getLine()]
            );
        }
    }

    /**
     * NEU v1.6.11: Schreibt den Inhalt des Warenkorbs (nur Baender) ins Log.
     * Rein lesend, eigenes try/catch.
     */
    private function protokolliereKorb(PluginConfig $config)
    {
        try {
            /** @var WarenkorbLeser $leser */
            $leser = pluginApp(WarenkorbLeser::class);
            $this->getLogger(self::LOG_KENNUNG)->error(
                '[MIRKA-KORB] Nach dem Entfernen (keine Fehlermeldung) | '
                . $leser->beschreibe($config, $leser->leseBaender($config))
            );
        } catch (\Throwable $t) {
            $this->getLogger(self::LOG_KENNUNG)->error(
                '[MIRKA-PROBLEM] Warenkorb nicht lesbar: ' . $t->getMessage()
            );
        }
    }

    /**
     * Wandelt ein Plenty-Modell ueber json_encode in ein Feld-Array
     * (Sandbox-Regel: kein dynamischer Zugriff auf Objekt-Eigenschaften).
     *
     * @param mixed $objekt
     * @return array
     */
    private function modellAlsFelder($objekt)
    {
        if (is_array($objekt)) {
            return $objekt;
        }
        if (!is_object($objekt)) {
            return [];
        }
        $json = @json_encode($objekt);
        if (is_string($json) && $json !== '' && $json !== 'null') {
            $arr = @json_decode($json, true);
            if (is_array($arr)) {
                return $arr;
            }
        }
        return [];
    }
}
