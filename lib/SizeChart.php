<?php
/**
 * Liest die halbe Brustweite pro Größe aus dem Text einer Maßtabelle (z. B. PDF-Produktdatenblatt).
 * Erkennt Zeilen wie "A - Half Chest 45.5 47.5 ..." oder "1/2 Brustweite 48 51 ...".
 */
class SizeChart
{
    public const SIZE_TOKENS = ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '2XL', '3XL', '4XL', '5XL', '6XL'];
    private const CHEST_LABELS = '/(half\s*chest|chest\s*width|1\/2\s*chest|1\/2\s*brust|brustweite|brustbreite|halbe\s*brust|largeur\s*poitrine|1\/2\s*poitrine)/i';

    /** @return array<string,float> Größe => halbe Brustweite in cm */
    public static function parseHalfChest(string $text): array
    {
        $tokens = preg_split('/\s+/u', trim($text));
        $tokens = array_values(array_filter($tokens, fn($t) => $t !== ''));
        $n = count($tokens);

        // 1) Größenkopf finden: längste Folge von Größen-Tokens
        $bestStart = -1; $bestLen = 0;
        for ($i = 0; $i < $n; $i++) {
            $j = $i;
            while ($j < $n && in_array(self::norm($tokens[$j]), self::SIZE_TOKENS, true)) $j++;
            if ($j - $i > $bestLen) { $bestLen = $j - $i; $bestStart = $i; }
        }
        if ($bestLen < 2) return [];
        $sizes = array_map([self::class, 'norm'], array_slice($tokens, $bestStart, $bestLen));

        // 2) Brust-Zeile finden und die folgenden Zahlen lesen
        $joined = implode(' ', $tokens);
        if (!preg_match(self::CHEST_LABELS, $joined, $m, PREG_OFFSET_CAPTURE)) return [];
        $after = substr($joined, $m[0][1] + strlen($m[0][0]));
        // Zahlen wie 45.5, 48,00 oder 52 (Einheiten wie "cm" dazwischen werden übersprungen)
        preg_match_all('/(?<![\w.,])(\d{2,3}(?:[.,]\d{1,2})?)(?![\w.,]?\d)/', $after, $nums);
        $values = array_slice($nums[1], 0, count($sizes));
        if (count($values) < count($sizes)) return [];

        $out = [];
        foreach ($sizes as $k => $s) {
            $v = (float)str_replace(',', '.', $values[$k]);
            // Plausibilität: halbe Brustweite Erwachsene/Kinder 25–90 cm
            if ($v < 25 || $v > 90) return [];
            $out[$s] = $v;
        }
        return $out;
    }

    public static function norm(string $t): string
    {
        $t = strtoupper(trim($t, " \t\n\r\0\x0B.,;:()|"));
        if ($t === '2XL') return 'XXL';
        // Texterkennung liest fette Einzelbuchstaben oft doppelt ("Ss", "Mm")
        if (preg_match('/^([SML])\1$/', $t, $m)) return $m[1];
        return $t;
    }
}
