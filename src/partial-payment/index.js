/**
 * External dependencies
 */
import { registerPlugin } from '@wordpress/plugins';
import { ExperimentalDiscountsMeta } from '@woocommerce/blocks-checkout';
import { getSetting } from '@woocommerce/settings';
import { __, sprintf } from '@wordpress/i18n';
import { decodeEntities } from '@wordpress/html-entities';
import { createInterpolateElement, useState } from '@wordpress/element';
import {
	ValidatedTextInput,
	Panel,
	Button,
} from '@woocommerce/blocks-components';

/**
 * Internal dependencies
 */
import './style.scss';

const { extensionCartUpdate } = window.wc.blocksCheckout;
const settings = getSetting( 'partial-payment_data' );

/**
 * Tells a guest that the cashback of a coupon needs an account.
 *
 * @param {Object} props            Props that the slot passes to its fills.
 * @param {Object} props.extensions Extension data of the cart.
 */
const GuestCouponNotice = ( { extensions } ) => (
	<div role="status">
		{ extensions?.[ 'woo-wallet' ]?.guest_cashback_coupon && (
			<p className="woo-wallet-guest-coupon-notice">
				{ createInterpolateElement(
					__(
						'You pay the full price now and get the coupon discount as wallet cashback. <a>Log in</a> or create an account to receive it.',
						'woo-wallet'
					),
					{
						a: (
							// eslint-disable-next-line jsx-a11y/anchor-has-content
							<a href={ settings.login_url } />
						),
					}
				) }
			</p>
		) }
	</div>
);

const render = () => {
	const [ partialPaymentAmount, setPartialPaymentAmount ] =
		settings.partial_payment_amount
			? useState( settings.partial_payment_amount )
			: useState( '' );
	const [ showSpinner, setShowSpinner ] = useState( false );
	const textInputId = `wc-block-components-partial-payment_input`;
	const buttonClickHandler = ( e ) => {
		e.preventDefault();
		setShowSpinner( true );
		extensionCartUpdate( {
			namespace: 'apply-partial-payment',
			data: {
				amount: partialPaymentAmount,
			},
		} ).then( () => {
			setShowSpinner( false );
		} );
	};

	const formatedBalance = () => {
		const {
			balance,
			currency_symbol,
			decimal_separator,
			thousand_separator,
			decimals,
		} = settings;
		// Ensure that the balance is a valid number
		const numericAmount = parseFloat( balance );
		if ( isNaN( numericAmount ) ) {
			return balance; // Return the original value if it's not a valid number
		}
		// Format the amount to the required number of decimal places
		const fixedAmount = numericAmount.toFixed( decimals );
		// Split the integer and decimal parts
		const parts = fixedAmount.split( '.' );
		// Add thousand separator to the integer part only
		parts[ 0 ] = parts[ 0 ].replace(
			/\B(?=(\d{3})+(?!\d))/g,
			thousand_separator
		);
		// Rejoin integer and decimal parts with the correct decimal separator
		const formattedAmount = parts.join( decimal_separator );
		return decodeEntities( `${ currency_symbol }${ formattedAmount }` );
	};

	return (
		<ExperimentalDiscountsMeta>
			<GuestCouponNotice />
			{ settings.active ? (
				<Panel
					className="wc-block-components-partial-payment-panel"
					initialOpen={ false }
					hasBorder={ true }
					headingLevel={ 2 }
					title={
						<span className="wc-block-components-partial-payment-panel__button-text">
							{
								/* translators: %s: formatted wallet balance */ sprintf(
									__(
										'You have %s in your wallet to spend!',
										'woo-wallet'
									),
									formatedBalance()
								)
							}
						</span>
					}
				>
					<div className="wc-block-components-partial-payment">
						<form
							className="wc-block-components-partial-payment_form"
							id="wc-block-components-partial-payment_form"
						>
							<ValidatedTextInput
								id={ textInputId }
								errorId="partial-payment-error"
								className="wc-block-components-partial-payment_input"
								label={ __( 'Enter amount', 'woo-wallet' ) }
								value={ partialPaymentAmount }
								onChange={ ( newPartialPaymentAmount ) => {
									setPartialPaymentAmount(
										newPartialPaymentAmount
									);
								} }
								focusOnMount={ true }
								validateOnMount={ false }
								showError={ true }
								type="number"
								validate={ ( value ) => {
									const num = parseFloat( value );
									if ( isNaN( num ) || num <= 0 ) {
										return __(
											'Please enter a valid amount greater than 0',
											'woo-wallet'
										);
									}
									if ( num > settings.balance ) {
										return __(
											'Amount cannot exceed your wallet balance',
											'woo-wallet'
										);
									}
									const maxAmount = parseFloat(
										settings.max_amount
									);
									if (
										! isNaN( maxAmount ) &&
										maxAmount > 0 &&
										num > maxAmount
									) {
										return __(
											'Amount cannot exceed the order total payable from your wallet',
											'woo-wallet'
										);
									}
								} }
							/>
							<Button
								className="wc-block-components-partial-payment_button"
								disabled={ ! partialPaymentAmount }
								showSpinner={ showSpinner }
								type="submit"
								onClick={ buttonClickHandler }
							>
								{ __( 'Apply', 'woo-wallet' ) }
							</Button>
						</form>
					</div>
				</Panel>
			) : (
				<></>
			) }
		</ExperimentalDiscountsMeta>
	);
};

registerPlugin( 'partial-payment-block', {
	render,
	scope: 'woocommerce-checkout',
} );
