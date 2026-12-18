<?php

declare(strict_types=1);

namespace App\Badge;

use App\Domain\Badge\BadgeColors;
use App\Domain\Badge\BadgeLimits;
use App\Domain\Badge\Box;
use App\Domain\Badge\SheetLayout;
use App\Entity\Enum\BadgeKind;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Rendu par `tecnickcom/tc-lib-pdf` (PHP pur, successeur de TCPDF) : aucun rendu HTML, aucun
 * service externe. Police IBM Plex Sans (SIL OFL 1.1) embarquée en sous-ensemble, à partir des
 * définitions converties de `resources/fonts` (voir resources/fonts/README.md).
 *
 * Trois variantes du même modèle (BADGE-02, « visuellement distinct ») : bénévole, bandeau en haut ;
 * animateur, bandeau en bas et filet sous l'évènement ; liste libre, bandeau en haut et même filet.
 * Un seul bord du badge est coloré : deux badges voisins ne se confondent pas à la coupe.
 */
#[AsAlias(BadgeRenderer::class)]
final readonly class TcLibPdfBadgeRenderer implements BadgeRenderer
{
    private const string TEXT_COLOR = '#161616';
    private const string EVENT_COLOR = '#393939';
    private const string RULE_COLOR = '#8d8d8d';
    private const float SECONDARY_PT = 11.0;
    private const float LOGO_GAP = 3.0;

    public function __construct(
        #[Autowire('%kernel.project_dir%/resources/fonts')]
        private string $fontDirectory,
        private int $maxSeconds = BadgeLimits::GENERATION_SECONDS,
    ) {
    }

    public function render(BadgeSheet $sheet): string
    {
        $deadline = hrtime(true) + $this->maxSeconds * 1_000_000_000;
        $layout = SheetLayout::for($sheet->format);
        $template = BadgeTemplate::for($sheet->format);
        $canvas = new PdfCanvas($this->fontDirectory, $sheet->printedLabel.' — '.$sheet->eventName);
        $logo = null === $sheet->logo ? null : LogoImage::prepare($sheet->logo);
        $logoId = null === $logo ? null : $canvas->addImage($logo);

        foreach (array_chunk($sheet->faces, $layout->perPage()) as $faces) {
            if (hrtime(true) >= $deadline) {
                throw new RenderingTimeout(\sprintf('Génération de plus de %d s.', $this->maxSeconds));
            }
            $canvas->addPage();
            foreach ($faces as $index => $face) {
                $this->badge($canvas, $template, $layout->badge($index), $sheet, $face, $logo, $logoId);
            }
            foreach ($layout->cropMarks(\count($faces)) as [$x1, $y1, $x2, $y2]) {
                $canvas->line($x1, $y1, $x2, $y2, SheetLayout::MARK_WIDTH, BadgeColors::BLACK);
            }
        }

        return $canvas->output();
    }

    private function badge(PdfCanvas $canvas, BadgeTemplate $template, Box $badge, BadgeSheet $sheet, BadgeFace $face, ?LogoImage $logo, ?int $logoId): void
    {
        $bandAtBottom = BadgeKind::Host === $sheet->kind;
        $left = $badge->x + $template->padding;
        $width = $badge->width - 2 * $template->padding;
        $center = $badge->x + $badge->width / 2;

        // Bandeau du type.
        $band = new Box($badge->x, $bandAtBottom ? $badge->bottom() - $template->bandHeight : $badge->y, $badge->width, $template->bandHeight);
        $canvas->fill($band, $sheet->color);
        $label = $canvas->fitter->line($canvas->text($sheet->printedLabel), $width, $template->labelMaxPt, $template->labelMinPt, true);
        $canvas->centered($label, $center, $band->y + $band->height / 2, true, BadgeColors::textOn($sheet->color));

        // Le reste : évènement et logo, nom, ligne secondaire.
        $top = ($bandAtBottom ? $badge->y : $band->bottom()) + $template->padding / 3;
        $bottom = ($bandAtBottom ? $band->y : $badge->bottom()) - $template->padding / 3;

        $eventLeft = $left;
        $eventWidth = $width;
        if (null !== $logo && null !== $logoId) {
            $scale = min($template->logoWidth / $logo->width, $template->logoHeight / $logo->height);
            [$logoWidth, $logoHeight] = [$logo->width * $scale, $logo->height * $scale];
            $zone = $template->logoAbove ? $template->logoHeight : $template->eventHeight;
            $canvas->image($logoId, new Box($template->logoAbove ? $center - $logoWidth / 2 : $left, $top + ($zone - $logoHeight) / 2, $logoWidth, $logoHeight));
            if ($template->logoAbove) {
                $top += $template->logoHeight;
            } else {
                $eventLeft += $logoWidth + self::LOGO_GAP;
                $eventWidth -= $logoWidth + self::LOGO_GAP;
            }
        }
        $event = $canvas->fitter->block($canvas->text($sheet->eventName), $eventWidth, $template->eventMaxPt, $template->eventMinPt, false);
        $canvas->centered($event, $eventLeft + $eventWidth / 2, $top + $template->eventHeight / 2, false, self::EVENT_COLOR);
        $top += $template->eventHeight;
        if (BadgeKind::Volunteer !== $sheet->kind) {
            $canvas->fill(new Box($left, $top, $width, $template->ruleHeight), $sheet->color);
            $top += $template->ruleHeight;
        }

        $secondary = $canvas->text($face->secondaryLine);
        if ('' !== $secondary) {
            $bottom -= $template->secondaryHeight;
            $canvas->centered($canvas->fitter->line($secondary, $width, self::SECONDARY_PT, self::SECONDARY_PT), $center, $bottom + $template->secondaryHeight / 2, false, self::TEXT_COLOR);
        }

        $name = $canvas->text($face->name);
        if ('' === $name) {
            // Badge vierge (BADGE-06) : un filet pour écrire le nom à la main.
            $y = $top + ($bottom - $top) * 0.7;
            $canvas->line($left, $y, $left + $width, $y, 0.2, self::RULE_COLOR);

            return;
        }
        $canvas->centered($canvas->fitter->name($name, $width), $center, ($top + $bottom) / 2, true, self::TEXT_COLOR);
    }
}
