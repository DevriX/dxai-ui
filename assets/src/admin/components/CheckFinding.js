import { __ } from '@wordpress/i18n';
import { findingLinkLabel } from '../importFlow';

/** Where a finding is, in words: none for the page's own content. */
const WHERE = {
	header: __( 'In the header.', 'dx-ui' ),
	footer: __( 'In the footer.', 'dx-ui' ),
};

/**
 * One finding of the import checks (Import_Audit::page()): what is wrong, where, the first tag it is about when there is one
 * (`snippet`), what to do about it (`fix`) and a link to where it is done. Read the same at the end of an import and on a
 * design's Pages tab.
 *
 * @param {Object} props
 * @param {Object} props.finding  check, detail, where, fix, snippet.
 * @param {string} props.link     Where it is fixed, or ''.
 * @param {string} props.tabLink  A tab of the design that fixes it, or ''.
 */
export default function CheckFinding( { finding, link = '', tabLink = '' } ) {
	return (
		<span className="dxui-check-finding">
			{ finding.check && <code>{ finding.check }</code> } { finding.detail }
			{ WHERE[ finding.where ] && <> { WHERE[ finding.where ] }</> }
			{ finding.snippet && <> <code className="dxui-check-finding__snippet">{ finding.snippet }</code></> }
			{ finding.fix && <span className="dxui-check-finding__fix"> { finding.fix }</span> }
			{ link && <> <a href={ link }>{ findingLinkLabel( finding ) }</a></> }
			{ ! link && tabLink && <> <a href={ tabLink }>{ __( 'Open the Blocks tab', 'dx-ui' ) }</a></> }
		</span>
	);
}
