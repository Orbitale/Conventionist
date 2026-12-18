<?php

declare(strict_types=1);

namespace App\Badge;

use App\Domain\Badge\BadgeText;
use App\Domain\Badge\Box;
use App\Domain\Badge\FittedText;
use App\Domain\Badge\SheetLayout;
use App\Domain\Badge\TextFitter;
use Com\Tecnick\Pdf\Tcpdf;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\String\UnicodeString;

/**
 * Surface de dessin d'une génération : un document PDF, ses deux polices et leur mesure. Toutes les
 * coordonnées sont en millimètres depuis le coin supérieur gauche de la page ; chaque méthode
 * ajoute à la page en cours.
 */
#[Exclude]
final class PdfCanvas
{
    private const string REGULAR = 'ibmplexsans';
    private const string BOLD = 'ibmplexsanssemib';
    private const float MM_PER_POINT = 25.4 / 72;
    /** Hauteur des capitales d'IBM Plex Sans, en fraction du corps. */
    private const float CAP_HEIGHT = 0.698;
    private const float LINE_HEIGHT = 1.25;

    public readonly TextFitter $fitter;
    private readonly Tcpdf $pdf;
    private readonly PdfTextMeasure $measure;
    private string $content = '';
    private bool $pageOpen = false;

    public function __construct(private readonly string $fontDirectory, string $title)
    {
        $this->measure = new PdfTextMeasure($this->measuringDocument(self::REGULAR), $this->measuringDocument(self::BOLD));
        $this->fitter = new TextFitter($this->measure);
        $this->pdf = $this->createDocument();
        $this->pdf->setCreator('Conventionist');
        $this->pdf->setTitle(BadgeText::printable($title));
    }

    public function addPage(): void
    {
        $this->closePage();
        $this->pdf->addPage(['format' => 'A4', 'orientation' => 'P', 'autobreak' => false]);
        $this->pageOpen = true;
    }

    public function output(): string
    {
        $this->closePage();

        return $this->pdf->getOutPDFString();
    }

    public function addImage(LogoImage $image): int
    {
        return $this->pdf->image->add('@'.$image->png);
    }

    public function image(int $id, Box $box): void
    {
        $this->content .= $this->pdf->image->getSetImage($id, $box->x, $box->y, $box->width, $box->height, SheetLayout::PAGE_HEIGHT);
    }

    public function fill(Box $box, string $color): void
    {
        $this->content .= $this->pdf->graph->getRect($box->x, $box->y, $box->width, $box->height, 'f', ['all' => ['fillColor' => $color, 'lineWidth' => 0]]);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width, string $color): void
    {
        $this->content .= $this->pdf->graph->getLine($x1, $y1, $x2, $y2, ['lineWidth' => $width, 'lineColor' => $color, 'lineCap' => 'butt']);
    }

    /**
     * Texte réellement imprimable : une ligne, sans caractère de contrôle, et sans caractère absent
     * de la police. Ceux-ci sont remplacés par leur forme simple (« ᵉ » → « e ») ou, à défaut,
     * translittérés (« 李小龙 » → « Li Xiao Long ») : un nom ne disparaît jamais d'un badge.
     */
    public function text(?string $text): string
    {
        $text = BadgeText::printable($text ?? '');
        $printable = $missing = '';
        foreach (mb_str_split($text) as $character) {
            if ($this->measure->has($character)) {
                $printable .= $this->fallback($missing).$character;
                $missing = '';
            } else {
                $missing .= $character;
            }
        }

        return BadgeText::line($printable.$this->fallback($missing));
    }

    /**
     * Lignes centrées autour d'un point ; le centrage vertical porte sur la hauteur des capitales.
     */
    public function centered(FittedText $text, float $centerX, float $centerY, bool $bold, string $color): void
    {
        $size = $text->sizePt * self::MM_PER_POINT;
        $lineHeight = $size * self::LINE_HEIGHT;
        $blockHeight = $size * self::CAP_HEIGHT + $lineHeight * (\count($text->lines) - 1);
        $baseline = $centerY - $blockHeight / 2 + $size * self::CAP_HEIGHT;

        $this->content .= $this->pdf->color->getPdfColor($color).$this->selectFont($this->pdf, $bold ? self::BOLD : self::REGULAR, $text->sizePt);
        foreach ($text->lines as $line) {
            $x = $centerX - $this->measure->width($line, $text->sizePt, $bold) / 2;
            // La bibliothèque remplace « ~#PN » et « ~#PT » par des numéros de page : dessinés en deux
            // morceaux, ces alias restent le texte saisi (SEC-16).
            foreach (preg_split('/(?<=~)(?=#)/', $line) ?: [] as $piece) {
                $this->content .= $this->pdf->getTextLine($piece, $x, $baseline, forcedir: 'L');
                $x += $this->measure->width($piece, $text->sizePt, $bold);
            }
            $baseline += $lineHeight;
        }
    }

    private function closePage(): void
    {
        if ($this->pageOpen) {
            $this->pdf->page->addContent($this->content);
            $this->content = '';
            $this->pageOpen = false;
        }
    }

    private function fallback(string $missing): string
    {
        if ('' === $missing) {
            return '';
        }
        $simple = new UnicodeString($missing)->normalize(UnicodeString::NFKC)->toString();
        if ('' !== $simple && array_all(mb_str_split($simple), $this->measure->has(...))) {
            return $simple;
        }
        // Marques invisibles seules (sélecteurs de variante, liants) : rien à dessiner.
        if (1 === preg_match('/^[\p{Cf}\p{Mn}]+$/u', $missing)) {
            return '';
        }

        return new UnicodeString($missing)->ascii()->title(true)->toString();
    }

    private function createDocument(): Tcpdf
    {
        // La bibliothèque ne lit que les dossiers explicitement autorisés : ici, les seules polices.
        // Aucun hôte distant n'est autorisé (valeur par défaut, écrite pour qu'elle se voie).
        return new Tcpdf(
            unit: 'mm',
            isunicode: true,
            subsetfont: true,
            compress: true,
            fileOptions: ['allowedPaths' => [$this->fontDirectory], 'allowedHosts' => []],
        );
    }

    private function measuringDocument(string $family): Tcpdf
    {
        $pdf = $this->createDocument();
        $pdf->addPage(['format' => 'A4']);
        $this->selectFont($pdf, $family, PdfTextMeasure::REFERENCE_PT);

        return $pdf;
    }

    private function selectFont(Tcpdf $pdf, string $family, float $sizePt): string
    {
        return $pdf->font->insert($pdf->pon, $family, '', $sizePt, null, null, $this->fontDirectory.'/'.$family.'.json', true)['out'];
    }
}
