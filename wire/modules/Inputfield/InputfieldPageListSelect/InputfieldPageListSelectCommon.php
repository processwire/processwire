<?php namespace ProcessWire;

/**
 * Common methods for InputfieldPageListSelect and InputfieldPageListSelectMultiple
 * 
 * @since 3.0.231
 * 
 */
trait InputfieldPageListSelectCommon {

	/**
	 * @var ProcessPageList|null 
	 * 
	 */
	protected $pageList = null;

	/**
	 * Render ready
	 * 
	 * @param string $name
	 * @param string $labelFieldName
	 *
	 */
	public function pageListReady($name, $labelFieldName) {
		if($this->pageList) return;
		$this->pageList = $this->wire()->modules->get('ProcessPageList'); // prerequisite module
		$this->pageList->setPageLabelField($name, $labelFieldName);
		$this->pageList->renderReady();
	}

	/**
	 * Get names of templates that selectable pages are limited to (from template_id and template_ids settings)
	 *
	 * Pages using other templates are still shown in the page list, so that their children can be
	 * reached, but they cannot be selected.
	 *
	 * @return array Template names, or blank array if not limited
	 * @since 3.0.278
	 *
	 */
	public function getSelectableTemplateNames() {
		$templates = $this->wire()->templates;
		$templateIDs = $this->get('template_ids');
		if(!is_array($templateIDs)) $templateIDs = array();
		$templateID = (int) $this->get('template_id');
		if($templateID) $templateIDs[] = $templateID;
		$names = array();
		foreach($templateIDs as $id) {
			$template = $templates->get((int) $id);
			if($template) $names[$template->name] = $template->name;
		}
		return array_values($names);
	}

	/**
	 * Render markup value for PageListSelect/PageListSelectMultiple
	 * 
	 * @param int|int[] $value
	 * @return string
	 * 
	 */
	public function renderMarkupValue($value) {
		if(empty($value)) return '';
		$pages = $this->wire()->pages;
		if(is_array($value)) {
			$labels = array();
			foreach($value as $id) {
				$page = $pages->get((int) "$id");
				$labels[] = $this->getPageLabel($page);
			}
			return '<ul><li>' . implode('</li><li>', $labels) . '</li></ul>';
		} else {
			$page = $pages->get((int) "$value");
			$label = $this->getPageLabel($page);
			return "<p>$label</p>";
		}
	}

	/**
	 * Get label to represent given $page
	 * 
	 * @param Page $page
	 * @return string
	 * 
	 */
	public function getPageLabel(Page $page) {
		if(!$page->id) return '';
		if(!$page->viewable(false)) {
			$label = sprintf($this->_('Page %d not viewable'), $page->id);
		} else if($this->hasInputfield instanceof InputfieldPage) {
			$label = $this->hasInputfield->getPageLabel($page);
		} else {
			$label = $page->getUnformatted('title|name');
		}
		return $this->wire()->sanitizer->entities($label);
	}

	/**
	 * Render an error message that a parent ID is missing in field settings
	 * 
	 * @return string
	 * 
	 */
	public function renderParentError() {
		return
			"<p class='error'>" .
			$this->_('Unable to render this field due to missing parent page in field settings.') .
			"</p>";
	}
}
