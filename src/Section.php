<?php

namespace GoogleChatConnector;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use GoogleChatConnector\Concerns\ValidatesCardComponents;
use GoogleChatConnector\Widgets\AbstractWidget;

class Section implements Arrayable
{
    use ValidatesCardComponents;

    /**
     * The section payload.
     *
     * @var array
     */
    protected $payload = [
        'widgets' => [],
    ];

    /**
     * Set the section header text.
     *
     * @param string $text
     * @return self
     */
    public function header(string $text): Section
    {
        $this->payload['header'] = $text;

        return $this;
    }

    public function setCollapsible(bool $collapsible): Section
    {
        $this->payload['collapsible'] = $collapsible;

        return $this;
    }

    /**
     * Number of widgets still shown when a collapsible section is collapsed.
     *
     * @param int $count
     * @return self
     */
    public function setUncollapsibleWidgetsCount(int $count): Section
    {
        $this->payload['uncollapsibleWidgetsCount'] = $count;

        return $this;
    }

    /**
     * Add one or more widgets to this section.
     *
     * @param \GoogleChatConnector\Widgets\AbstractWidget|\GoogleChatConnector\Widgets\AbstractWidget[] $widget
     * @return self
     */
    public function widget($widget): Section
    {
        $widgets = Arr::wrap($widget);

        $this->guardOnlyInstancesOf(AbstractWidget::class, $widgets);

        $this->payload['widgets'] = array_merge($this->payload['widgets'], $widgets);

        return $this;
    }

    /**
     * Serialize the section to an array representation.
     *
     * @return array
     */
    public function toArray()
    {
        return $this->payload;
    }

    /**
     * Return a new Google Chat Section instance.
     *
     * @param \GoogleChatConnector\Widgets\AbstractWidget|\GoogleChatConnector\Widgets\AbstractWidget[] $widgets
     * @return self
     */
    public static function create($widgets = null): Section
    {
        $section = new static;

        if ($widgets) {
            $section->widget($widgets);
        }

        return $section;
    }
}
