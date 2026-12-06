<?php
/**
 * Static functions called by various outside hooks, as well as by
 * extension.json.
 *
 * @author Yaron Koren
 * @file
 * @ingroup FlexDiagrams
 */

use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Parsoid\Utils\ContentUtils;
use Wikimedia\Parsoid\Utils\DOMCompat;
use Wikimedia\Parsoid\Utils\DOMUtils;

class FDHooks {

	public static function registerExtension() {
		define( 'CONTENT_MODEL_FD_BPMN', 'flexdiagrams-bpmn' );
		define( 'CONTENT_MODEL_FD_GANTT', 'flexdiagrams-gantt' );
		define( 'CONTENT_MODEL_FD_DRAWIO', 'flexdiagrams-drawio' );
		define( 'CONTENT_MODEL_FD_MERMAID', 'flexdiagrams-mermaid' );
		define( 'CONTENT_MODEL_FD_DOT', 'flexdiagrams-dot' );
	}

	/**
	 * Register the namespaces for Flex Diagrams.
	 * @see https://www.mediawiki.org/wiki/Manual:Hooks/CanonicalNamespaces
	 *
	 * @param array &$list
	 */
	public static function registerNamespaces( array &$list ) {
		if ( !defined( 'FD_NS_BPMN' ) ) {
			define( 'FD_NS_BPMN', 740 );
			define( 'FD_NS_BPMN_TALK', 741 );
		}
		if ( !defined( 'FD_NS_GANTT' ) ) {
			define( 'FD_NS_GANTT', 742 );
			define( 'FD_NS_GANTT_TALK', 743 );
		}
		if ( !defined( 'FD_NS_MERMAID' ) ) {
			define( 'FD_NS_MERMAID', 744 );
			define( 'FD_NS_MERMAID_TALK', 745 );
		}
		if ( !defined( 'FD_NS_DRAWIO' ) ) {
			define( 'FD_NS_DRAWIO', 746 );
			define( 'FD_NS_DRAWIO_TALK', 747 );
		}
		if ( !defined( 'FD_NS_DOT' ) ) {
			define( 'FD_NS_DOT', 748 );
			define( 'FD_NS_DOT_TALK', 749 );
		}

		$list[FD_NS_BPMN] = 'BPMN';
		$list[FD_NS_BPMN_TALK] = 'BPMN_talk';
		$list[FD_NS_GANTT] = 'Gantt';
		$list[FD_NS_GANTT_TALK] = 'Gantt_talk';
		$list[FD_NS_DRAWIO] = 'Drawio';
		$list[FD_NS_DRAWIO_TALK] = 'Drawio_talk';
		$list[FD_NS_MERMAID] = 'Mermaid';
		$list[FD_NS_MERMAID_TALK] = 'Mermaid_talk';
		$list[FD_NS_DOT] = 'DOT';
		$list[FD_NS_DOT_TALK] = 'DOT_talk';
	}

	public static function registerParserFunctions( &$parser ) {
		$parser->setFunctionHook( 'display_diagram', [ 'FDDisplayDiagram', 'run' ] );
	}

	static function setGlobalJSVariables( &$vars ) {
		global $wgServer, $wgScript;

		$vars['wgServer'] = $wgServer;
		$vars['wgScript'] = $wgScript;
	}

	/**
	 * Called by the ArticleRevisionViewCustom hook.
	 *
	 * Display, in the "subtitle", the names of any pages that link to the diagram
	 * currently being seen.
	 * (The argument types can be added to the header once support for MW < 1.41 is
	 * removed.)
	 *
	 * @param RevisionRecord $revision
	 * @param Title $title
	 * @param int $oldId
	 * @param OutputPage $output
	 */
	public static function displayIncomingLinks( $revision, $title, $oldId, $output ) {
		global $wgFlexDiagramsEnabledFormats;

		$namespace = $title->getNamespace();
		if ( !in_array( $namespace, $wgFlexDiagramsEnabledFormats ) ) {
			return;
		}

		$linksToThisPage = $title->getLinksTo();
		if ( count( $linksToThisPage ) == 0 ) {
			return;
		}

		$linkRenderer = MediaWikiServices::getInstance()->getLinkRenderer();
		$linkingPagesText = '';
		foreach ( $linksToThisPage as $i => $linkingTitle ) {
			if ( $i > 0 ) {
				$linkingPagesText .= ', ';
			}
			$linkingTitleName = $linkingTitle->getFullText();
			$linkingPagesText .= "[[:$linkingTitleName|$linkingTitleName]]";
		}
		$text = wfMessage( 'flexdiagrams-linkingpages', $linkingPagesText )->parse();
		$output->addSubtitle( $text );
	}

	public static function disableParserCache( Parser &$parser, string &$text ) {
		$title = $parser->getTitle();
		$ns = $title->getNamespace();
		if ( $ns == FD_NS_BPMN || $ns == FD_NS_GANTT || $ns == FD_NS_MERMAID || $ns == FD_NS_DOT ) {
			$parser->getOutput()->updateCacheExpiry( 0 );
		}
	}

	/**
	 * Called by the HtmlPageLinkRendererEnd hook.
	 *
	 * Point red links to any diagram pages to "action=editdiagram".
	 *
	 * @param LinkRenderer $linkRenderer
	 * @param Title $target
	 * @param bool $isKnown
	 * @param string &$text
	 * @param array &$attribs
	 * @param bool &$ret
	 */
	static function linkToEditDiagramAction( MediaWiki\Linker\LinkRenderer $linkRenderer, $target, $isKnown,
		&$text, &$attribs, &$ret ) {
		global $wgFlexDiagramsEnabledFormats;

		// If it's not a broken (red) link, exit.
		if ( $isKnown ) {
			return;
		}
		$namespace = $target->getNamespace();
		if ( !in_array( $namespace, $wgFlexDiagramsEnabledFormats ) ) {
			return;
		}

		// The class of $target can be either Title or TitleValue.
		$title = Title::newFromLinkTarget( $target );
		$attribs['href'] = $title->getLinkURL( [ 'action' => 'editdiagram', 'redlink' => '1' ] );
	}

	public static function linkToEditDiagramActionParsoid( $parserOutput, &$text, &$options ): void {
		global $wgFlexDiagramsEnabledFormats;

		if ( !str_contains( $text, 'mw:WikiLink' ) ) {
			// Only run this if Parsoid was used (and the text contains links).
			return;
		}

		$fragment = DOMUtils::parseHTMLToFragment( DOMCompat::newDocument( true ), $text );
		$changed = false;
		foreach ( DOMCompat::querySelectorAll( $fragment, 'a[rel~="mw:WikiLink"]' ) as $link ) {
			if ( !DOMCompat::getClassList( $link )->contains( 'new' ) ) {
				// Broken/red links only.
				continue;
			}

			$href = $link->getAttribute( 'href' );
			if ( $href == '' || !str_starts_with( $href, './' ) ) {
				continue;
			}

			// Extract "A" from "./A?B#C" or "./A#B?C".
			$path = explode( '?', explode( '#', substr( $href, 2 ), 2 )[0], 2 )[0];
			$target = Title::newFromText( rawurldecode( $path ) );
			if ( $target === null ) {
				continue;
			}

			$namespace = $target->getNamespace();
			if ( !in_array( $namespace, $wgFlexDiagramsEnabledFormats ) ) {
				continue;
			}

			// If we're still here, it's a link to a nonexistent diagram page -
			// change "action=edit" to "action=editdiagram".
			$newURL = preg_replace( '/([?&])action=edit(?=&|#|$)/', '$1action=editdiagram', $href );
			$link->setAttribute( 'href', $newURL );
			$changed = true;
		}

		if ( $changed ) {
			$text = ContentUtils::toXML( $fragment, [ 'innerXML' => true ] );
		}
	}

}
