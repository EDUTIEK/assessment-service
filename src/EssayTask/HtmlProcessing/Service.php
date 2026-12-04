<?php

namespace Edutiek\AssessmentService\EssayTask\HtmlProcessing;

use DOMDocument;
use Edutiek\AssessmentService\Assessment\Data\CorrectionSettings as CorrectionSettings;
use Edutiek\AssessmentService\Assessment\TaskInterfaces\GradingPosition;
use Edutiek\AssessmentService\EssayTask\Data\Essay;
use Edutiek\AssessmentService\EssayTask\Data\WritingSettings;
use Edutiek\AssessmentService\System\Data\Config;
use Edutiek\AssessmentService\System\HtmlProcessing\FullService as SystemHtmlProcessing;
use Edutiek\AssessmentService\System\Data\Config as SystemConfig;
use Edutiek\AssessmentService\System\HtmlProcessing\ServiceVersion;
use Edutiek\AssessmentService\System\Language\FullService as LanguageService;
use Edutiek\AssessmentService\Task\CorrectorComment\CorrectorCommentInfo;
use Edutiek\AssessmentService\Task\CorrectorComment\InfoService as CommentsService;
use Edutiek\AssessmentService\EssayTask\Data\CorrectionMark;

/**
 * Tool for processing HTML code coming from the rich text editor
 */
class Service implements FullService
{
    /**
     * A static instance is needed for calls from XSLT
     * It must be set to the current object before
     */
    public static self $instance;

    /**
     * All Comments that should be merged
     * @var CorrectorCommentInfo[]
     */
    private array $all_infos = [];

    /**
     * Comments for the current paragraph
     * @var CorrectorCommentInfo[]
     */
    private array $current_infos = [];

    /**
     * Cached dompdf styles for wavy underlines, keyed by color
     * dompdf draws only solid text-decoration, so each color is a PNG tile
     * @var array<string, string>
     */
    private array $wave_underline_styles = [];

    public function __construct(
        private readonly WritingSettings $writing_settings,
        private readonly CorrectionSettings $correction_settings,
        private readonly CommentsService $comments_service,
        private readonly SystemHtmlProcessing $processor,
        private readonly SystemConfig $config,
        private readonly LanguageService $lang
    ) {
    }

    public function getWrittenTextForCorrection(?Essay $essay): string
    {
        return $this->processor->getContentForMarking(
            (string) $essay?->getWrittenText(),
            $this->writing_settings->getAddParagraphNumbers(),
            $this->writing_settings->getHeadlineScheme(),
            $essay?->getServiceVersion() ?? ServiceVersion::current()
        );
    }

    public function getWrittenTextForPdf(?Essay $essay): string
    {
        return $this->processor->getContentForPdf(
            (string) $essay?->getWrittenText(),
            $this->writing_settings->getAddParagraphNumbers(),
            $this->writing_settings->getHeadlineScheme(),
            $essay?->getServiceVersion() ?? ServiceVersion::current()
        );
    }

    public function getCorrectedTextForPdf(?Essay $essay, array $infos, bool $add_comments = true): string
    {
        self::$instance = $this;
        $this->all_infos = $infos;
        $this->current_infos = [];

        $html = $this->getWrittenTextForCorrection($essay);

        $html = $this->processor->replaceCustomMarkup($html);
        $html = $this->processor->processXslt(
            $html,
            __DIR__ . '/xsl/comments.xsl',
            $this->writing_settings->getHeadlineScheme(),
            $essay?->getServiceVersion() ?? ServiceVersion::current(),
            [
                'add_comments' => (int) $add_comments
            ]
        );

        $html = $this->processor->addContentStyles(
            $html,
            $this->writing_settings->getAddParagraphNumbers(),
            $this->writing_settings->getHeadlineScheme()
        );

        $html = $this->processor->addCorrectionStyles($html);

        return $html;
    }

    /**
     * @param CorrectorCommentInfo[] $infos
     */
    public function getCommentsHtml(array $infos): string
    {
        $data = [
            'style' => file_get_contents(__DIR__ . '/templates/list_comments.css'),
            'comments' => []
        ];

        foreach ($infos as $info) {
            $points = null;
            if ($info->getPoints() == 1) {
               $points = $this->lang->txt('1_point');
            } elseif ($info->getPoints() != 0) {
                $points = sprintf($this->lang->txt('x_points'), $info->getPoints());
            }

            if ($info->hasDetailsToShow()) {
                $data['comments'][] = [
                   'color' => $this->getTextBackgroundColor([$info]),
                   'label' => ($this->correction_settings->hasMultipleCorrectors() ? $info->getPositionText() . ' ' : '') . $info->getLabel(),
                   'symbol' => $this->comments_service->getSymbolForLabel($info->getSymbol()),
                   'rating' => $info->getRatingText(),
                   'comment' => empty($info->getComment()) ? null : nl2br($this->quote($info->getComment()->getComment()), true),
                   'points' => $points
                ];
            }
        }

        $html = $this->processor->fillTemplate(__DIR__ . '/templates/list_comments.html', $data);

        // remove ascii control characters except tab, cr and lf
        $html = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $html);
        return $html;
    }

    private function quote($html): string
    {
        return htmlspecialchars($html, ENT_NOQUOTES, 'UTF-8');
    }

    /**
     * Get the backgound color for marking text
     * If multiple correctors marked the same text then the latest wins
     * @param CorrectorCommentInfo[] $infos
     */
    private function getTextBackgroundColor(array $infos): string
    {
        $colors = [];
        foreach ($infos as $info) {
            switch ($info->getPosition()) {
                case GradingPosition::FIRST:
                    $colors[0] = $this->config->getCorrector1Color() ?? Config::DEFAULT_CORRECTOR1_COLOR;
                    break;
                case GradingPosition::SECOND:
                    $colors[1] = $this->config->getCorrector2Color() ?? Config::DEFAULT_CORRECTOR2_COLOR;
                    break;
                case GradingPosition::STITCH:
                    $colors[2] = $this->config->getCorrector3Color() ?? Config::DEFAULT_CORRECTOR2_COLOR;
                    break;
            }
        }

        if (!empty($colors)) {
            return '#' . $colors[max(array_keys($colors))];
        }

        return 'inherit';
    }

    /**
     * Get the background color for marking text
     * If multiple correctors marked the same text then the latest wins
     * @param CorrectorCommentInfo[] $infos
     */
    private function getCommentStyle(array $infos): string
    {
        if (empty($infos)) {
            return '';
        }

        /** @var CorrectorCommentInfo $info */
        usort($infos, fn(CorrectorCommentInfo $a, CorrectorCommentInfo $b) => $a->getPosition() <=> $b->getPosition());
        $info = end($infos);

        $color = '#' . match($info->getPosition()) {
            GradingPosition::FIRST => $this->config->getCorrector1Color() ?? Config::DEFAULT_CORRECTOR1_COLOR,
            GradingPosition::SECOND => $this->config->getCorrector2Color() ?? Config::DEFAULT_CORRECTOR2_COLOR,
            GradingPosition::STITCH => $this->config->getCorrector3Color() ?? Config::DEFAULT_CORRECTOR3_COLOR,
        };

        $list_marks = $info->getMarks();
        $mark = reset($list_marks);

        if ($mark) {
            switch ($mark?->getShape()) {
                case CorrectionMark::SHAPE_TEXT_UNDERLINE:
                    return 'border-bottom: 2px solid ' .  $color . ';';

                case CorrectionMark::SHAPE_TEXT_WAVE:
                    return $this->getWaveUnderlineStyle($color);

                case CorrectionMark::SHAPE_TEXT_VLINE:
                    // Drawn by .xlas-vline::after in correction.css. The custom property
                    // carries the color; dompdf has no other way to pass it to the pseudo element.
                    return '--xlas-vline: ' . $color . ';';

                case CorrectionMark::SHAPE_TEXT_MARKER:
                default:
                    return 'background-color: ' . $color . ';';
            }
        }

        return 'background-color: ' . $color . ';';
    }

    /**
     * Wavy underline that dompdf can paint.
     * text-decoration: wavy is ignored, and SVG backgrounds are not supported.
     * A transparent PNG of one sine period is repeated along the bottom of the span.
     */
    private function getWaveUnderlineStyle(string $color): string
    {
        if (isset($this->wave_underline_styles[$color])) {
            return $this->wave_underline_styles[$color];
        }

        $png = $this->createWaveUnderlinePng($color);
        if ($png === null) {
            $style = 'border-bottom: 2px dashed ' . $color . ';';
        } else {
            // The tile is drawn larger than these CSS sizes. dompdf scales it down,
            // which keeps the sine smooth. The padding holds the wave under the glyphs.
            $uri = 'data:image/png;base64,' . base64_encode($png);
            $style = "background-image:url('" . $uri . "');"
                . 'background-repeat:repeat-x;'
                . 'background-position:left bottom;'
                . 'background-size:9px 4px;'
                . 'padding-bottom:2px;';
        }

        $this->wave_underline_styles[$color] = $style;
        return $style;
    }

    /**
     * One horizontal period of a wavy underline in $color (#rrggbb)
     * Canvas is 54×24 px and is displayed at 9×4 px, so the stroke is about 1.6 px.
     */
    private function createWaveUnderlinePng(string $color): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !preg_match('/^#([0-9a-fA-F]{6})$/', $color, $match)) {
            return null;
        }

        $red = hexdec(substr($match[1], 0, 2));
        $green = hexdec(substr($match[1], 2, 2));
        $blue = hexdec(substr($match[1], 4, 2));

        $width = 54;
        $height = 24;
        $stroke = 9.6;

        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $clear = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $clear);

        $half = $stroke / 2;
        $amplitude = ($height - $stroke) / 2;
        $middle = ($height - 1) / 2;
        $reach = (int) ceil($half + 2);
        $edge = 1.15;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $distance = INF;
                for ($dx = -$reach; $dx <= $reach; $dx++) {
                    $sample_x = ($x + $dx) % $width;
                    if ($sample_x < 0) {
                        $sample_x += $width;
                    }
                    $curve_y = $middle - cos(2 * M_PI * $sample_x / $width) * $amplitude;
                    $distance = min($distance, hypot($dx, $y - $curve_y));
                }

                if ($distance >= $half + $edge) {
                    continue;
                }

                $alpha = $distance <= $half - $edge
                    ? 0
                    : (int) round(($distance - ($half - $edge)) / (2 * $edge) * 127);
                imagesetpixel($image, $x, $y, imagecolorallocatealpha($image, $red, $green, $blue, $alpha));
            }
        }

        ob_start();
        $written = imagepng($image);
        $png = ob_get_clean();
        if (PHP_MAJOR_VERSION < 8) {
            imagedestroy($image);
        }

        if ($written === false || $png === false || $png === '') {
            return null;
        }

        return $png;
    }

    /**
     * Marked spans for a vertical line in the left margin.
     * Called from comments.xsl. A long word is split into short spans: dompdf
     * paints the line only on the line box where a span ends, so each piece of
     * a wrapped word has to be its own span. Short words stay in one span.
     */
    public static function vlineSpans(string $style, string $text): \DOMElement
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->createElement('root');
        $doc->appendChild($root);

        foreach (self::vlineChunks($text) as $chunk) {
            $span = $doc->createElement('span');
            $span->setAttribute('class', 'xlas-vline');
            $span->setAttribute('style', $style);
            $span->appendChild($doc->createTextNode($chunk));
            $root->appendChild($span);
        }

        return $root;
    }

    /**
     * @return string[]
     */
    private static function vlineChunks(string $text): array
    {
        if ($text === '') {
            return [];
        }

        if (preg_match('/^(.*?)(\s*)$/u', $text, $match)) {
            $word = $match[1];
            $space = $match[2];
        } else {
            $word = $text;
            $space = '';
        }

        // 12 characters stay on one line even in the narrow comment column.
        $size = 12;
        if (mb_strlen($word) <= $size * 2) {
            return [$text];
        }

        $chunks = [];
        $length = mb_strlen($word);
        for ($offset = 0; $offset < $length; $offset += $size) {
            $chunks[] = mb_substr($word, $offset, $size);
        }
        $chunks[array_key_last($chunks)] .= $space;

        return $chunks;
    }

    /**
     * Initialize the collection of comments for the current paragraph
     */
    public static function initCurrentComments(string $paraNumber)
    {
        self::$instance->current_infos = self::$instance->comments_service->filterAndLabelInfos(
            self::$instance->all_infos,
            (int) $paraNumber,
        );
    }

    /**
     * Get a label if a comment starts at the given word
     */
    public static function commentLabel(string $wordNumber): string
    {
        $labels = [];
        foreach (self::$instance->current_infos as $info) {

            if ((int) $wordNumber == $info->getComment()->getStartPosition()) {
                $parts = [];
                if (!empty($info->getLabel())) {
                    $parts[] = $info->getLabel();
                }
                if (!empty($info->getSymbol())) {
                    $parts[] = self::$instance->comments_service->getSymbolForLabel($info->getSymbol());
                }
                if (!empty($parts)) {
                    $labels[] = implode(' ', $parts);
                }
            }
        }
        return (implode(', ', $labels));
    }


    /**
     * Get the background color for the word
     */
    public static function commentStyle(string $wordNumber): string
    {
        $infos = [];
        foreach (self::$instance->current_infos as $info) {
            if ((int) $wordNumber >= $info->getComment()->getStartPosition() && (int) $wordNumber <= $info->getComment()->getEndPosition()) {
                $infos[] = $info;
            }
        }
        return self::$instance->getCommentStyle($infos);
    }

    /**
     * Get the comments for the current paragraph
     * @return \DOMElement
     * @throws \DOMException
     */
    public static function getCurrentComments(): \DOMElement
    {
        $html = self::$instance->getCommentsHtml(self::$instance->current_infos);

        $doc = new DOMDocument();
        $doc->loadXML('<root xml:id="root">' . $html . '</root>');
        return $doc->getElementById('root');
    }
}
