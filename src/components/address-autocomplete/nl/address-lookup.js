import { __ } from '@wordpress/i18n';
import { useState, useEffect, useCallback, useRef, forwardRef, useImperativeHandle } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { ValidatedTextInput, Spinner } from '@woocommerce/blocks-components';
import { VALIDATION_STORE_KEY } from '@woocommerce/block-data';
import { settings } from '..';
import { useStoredAddress } from '../hooks';
import { validateStoreAddress, extractHouseNumber, validatePoBox } from '../utils';
import { HouseNumberSelect, LookupError } from '.';
import {
	ADDRESS_LOOKUP_DELAY,
	POSTCODE_REGEX,
	HOUSE_NUMBER_REGEX,
	ADDRESS_RESULT_STATUS,
	ADDITION_PLACEHOLDER_VALUE,
} from './constants';
import { getAddress } from './api';

const initHouseNumber = ({address_1, address_2}) => extractHouseNumber(`${address_1} ${address_2}`) ?? '';

const AddressLookup = forwardRef(
(
	{
		addressType,
		address,
		setAddress,
		setFormattedAddress,
		addressRef,
		resetAddress,
		setIsApiDown,
	},
	ref
) => {
	const postcodeInputId = `${addressType}-postcode-eu-postcode`,
		houseNumberInputId = `${addressType}-postcode-eu-house_number`,
		houseNumberSelectId = `${addressType}-postcode-eu-house_number_select`,
		lookupErrorId = `${addressType}-postcode-eu-address-lookup-error`,
		[postcodeValue, setPostcodeValue] = useState(address.postcode ?? ''),
		[houseNumberValue, setHouseNumberValue] = useState(() => initHouseNumber(address)),
		[houseNumberAdditionValue, setHouseNumberAdditionValue] = useState(ADDITION_PLACEHOLDER_VALUE),
		[houseNumberOptions, setHouseNumberOptions] = useState([]),
		[parsedPostcodeValue, setParsedPostcodeValue] = useState(null),
		[parsedHouseNumberValue, setParsedHouseNumberValue] = useState(null),
		[isLoading, setIsLoading] = useState(false),
		[addressLookupResult, setAddressLookupResult] = useState({
			status: null,
			address: null
		}),
		lookupTimeoutRef = useRef(),
		{setValidationErrors, clearValidationError, hideValidationError} = useDispatch(VALIDATION_STORE_KEY),
		storedAddress = useStoredAddress(addressType),
		initStoredAddressRef = useRef(!storedAddress.isExpired() && storedAddress.isEqual(addressRef.current)),
		postcodeInputRef = useRef(null),
		houseNumberInputRef = useRef(null),
		postcodeErrorMessage = __('Please enter a valid postcode', 'postcode-eu-address-validation'),
		houseNumberErrorMessage = __('Please enter a valid house number', 'postcode-eu-address-validation'),
		isStoreAddressValid = useSelect((select) => validateStoreAddress(addressType, select), [addressType]);

	const isOptional = useCallback(() => validateStoreAddress(addressType) , [addressType]);

	// The validation store only keeps an error if the input element itself reports a validation message.
	const validatePostcode = useCallback((inputElement) => {
		const match = POSTCODE_REGEX.exec(inputElement.value),
			isValid = isOptional() || match !== null;
		setParsedPostcodeValue(match === null ? null : match[1] + match[2]);
		inputElement.setCustomValidity(isValid ? '' : postcodeErrorMessage);
		return isValid;
	}, [isOptional, postcodeErrorMessage]);

	const validateHouseNumber = useCallback((inputElement) => {
		const match = HOUSE_NUMBER_REGEX.exec(inputElement.value),
			isValid = isOptional() || match !== null;
		setParsedHouseNumberValue(match === null ? null : `${match[1]} ${match[2]?.trim() ?? ''}`.trim());
		inputElement.setCustomValidity(isValid ? '' : houseNumberErrorMessage);
		return isValid;
	}, [isOptional, houseNumberErrorMessage]);

	// Both inputs are only required while the store address is invalid, so revalidate when that changes.
	// Otherwise checkout submit would only show errors on the hidden address fields.
	useEffect(() => {
		const inputs = [[postcodeInputId, postcodeInputRef], [houseNumberInputId, houseNumberInputRef]];
		for (const [inputId, inputRef] of inputs)
		{
			inputRef.current?.revalidate?.();

			if (document.activeElement?.id === inputId)
			{
				hideValidationError(inputId); // No errors while typing, checkout submit will show them.
			}
		}
	}, [
		isStoreAddressValid,
		postcodeInputId,
		houseNumberInputId,
		hideValidationError,
	]);

	const checkAddressStatus = useCallback(({status, address}) => {
		clearValidationError(lookupErrorId);

		if (status === ADDRESS_RESULT_STATUS.NOT_FOUND)
		{
			setValidationErrors({
				[lookupErrorId]: {
					message: __('Address not found.', 'postcode-eu-address-validation'),
					hidden: false,
				},
			});
		}
		else if (status === ADDRESS_RESULT_STATUS.ADDITION_INCORRECT)
		{
			const options = address.houseNumberAdditions.map((addition) => ({
				value: addition,
				label: `${address.houseNumber} ${addition}`.trim(),
			}));

			if (typeof address.unknownHouseNumberAddition === 'string')
			{
				const labelSuffix = __('unknown addition', 'postcode-eu-address-validation');
				options.push({
					value: address.unknownHouseNumberAddition,
					label: `${address.houseNumber} ${address.unknownHouseNumberAddition} (${labelSuffix})`,
				});
			}

			setHouseNumberOptions(options);
		}
		else if (status === ADDRESS_RESULT_STATUS.PO_BOX_NOT_ALLOWED)
		{
			setValidationErrors({
				[lookupErrorId]: {
					message: __('Sorry, we cannot ship to a PO Box address.', 'postcode-eu-address-validation'),
					hidden: false,
				},
			});
		}
	}, [
		clearValidationError,
		lookupErrorId,
		setValidationErrors,
		setHouseNumberOptions,
	]);

	useImperativeHandle(ref, () => ({
		reset: () => {
			resetAddress();
			setPostcodeValue('');
			setHouseNumberValue('');
			setHouseNumberOptions([]);
			setHouseNumberAdditionValue(ADDITION_PLACEHOLDER_VALUE);
		},
		focus: () => postcodeInputRef.current?.focus(),
	}));

	useEffect(() => {
		if (!initStoredAddressRef.current)
		{
			if (!addressRef.current?.address_1 && !addressRef.current?.city && !addressRef.current?.postcode)
			{
				resetAddress();
			}

			setHouseNumberOptions([]);
			setHouseNumberAdditionValue(ADDITION_PLACEHOLDER_VALUE);
		}

		if (parsedPostcodeValue === null || parsedHouseNumberValue === null)
		{
			return;
		}

		if (initStoredAddressRef.current)
		{
			initStoredAddressRef.current = false;
			return;
		}

		lookupTimeoutRef.current = window.setTimeout(() => {
			setIsLoading(true);

			getAddress(parsedPostcodeValue, parsedHouseNumberValue)
				.then((response) => {
					if (response.address && response.address.addressType === 'PO box' && !validatePoBox(addressType))
					{
						response.status = ADDRESS_RESULT_STATUS.PO_BOX_NOT_ALLOWED;
					}
					checkAddressStatus(response);
					setAddressLookupResult(response);
				})
				.catch((error) => {
					if (error.cause?.status === 503)
					{
						setIsApiDown(true);
					}

					setValidationErrors({
						[lookupErrorId]: {
							message: __(
								'An error has occurred. Please try again later or contact us.',
								'postcode-eu-address-validation'
							),
							hidden: false,
						},
					});
				})
				.finally(() => setIsLoading(false));
		}, ADDRESS_LOOKUP_DELAY);

		return () => window.clearTimeout(lookupTimeoutRef.current);
	}, [
		resetAddress,
		setHouseNumberOptions,
		setHouseNumberAdditionValue,
		parsedPostcodeValue,
		parsedHouseNumberValue,
		setIsLoading,
		addressType,
		checkAddressStatus,
		setAddressLookupResult,
		setIsApiDown,
		setValidationErrors,
		lookupErrorId,
		addressRef,
	]);

	useEffect(() => {
		if (initStoredAddressRef.current)
		{
			setFormattedAddress(storedAddress.get().mailLines.join('\n'));
			return;
		}

		const {status, address} = addressLookupResult;
		if (status === ADDRESS_RESULT_STATUS.VALID)
		{
			const mailLines = [
				address.streetLine,
				`${address.postcode}  ${address.city}`,
			];

			setAddress(address, mailLines);

			if (settings.displayMode === 'default')
			{
				setFormattedAddress(mailLines.join('\n'));
			}
		}
		else
		{
			resetAddress();
			setFormattedAddress(null);
		}
	}, [
		addressLookupResult,
		setFormattedAddress,
		storedAddress,
		setAddress,
		addressRef,
		resetAddress,
	]);

	// Remove validation errors when unmounted.
	useEffect(() => () => clearValidationError(lookupErrorId), [clearValidationError, lookupErrorId]);

	useEffect(() => {
		if (initStoredAddressRef.current)
		{
			return;
		}

		setAddressLookupResult((result) => {
			if (result.address === null)
			{
				return result;
			}

			const isPlaceholder = houseNumberAdditionValue === ADDITION_PLACEHOLDER_VALUE,
				houseNumberAddition = isPlaceholder ? null : houseNumberAdditionValue,
				building = `${result.address.houseNumber} ${houseNumberAddition ?? ''}`.trim();

			return {
				address: {
					...result.address,
					houseNumberAddition,
					building,
					streetLine: `${result.address.street} ${building}`,
				},
				status: isPlaceholder ? null : ADDRESS_RESULT_STATUS.VALID,
			};
		});
	}, [
		houseNumberAdditionValue,
		setAddressLookupResult,
	]);

	return (
		<>
			<ValidatedTextInput
				id={postcodeInputId}
				ref={postcodeInputRef}
				label={__('Postcode', 'postcode-eu-address-validation')}
				value={postcodeValue}
				autoComplete="postcode-eu-autofill-disabled"
				onChange={setPostcodeValue}
				customValidation={validatePostcode}
				errorMessage={postcodeErrorMessage}
			/>

			<ValidatedTextInput
				id={houseNumberInputId}
				ref={houseNumberInputRef}
				label={__('House number and addition', 'postcode-eu-address-validation')}
				value={houseNumberValue}
				autoComplete="postcode-eu-autofill-disabled"
				onChange={setHouseNumberValue}
				customValidation={validateHouseNumber}
				errorMessage={houseNumberErrorMessage}
			/>

			{houseNumberOptions.length > 0 && (
				<HouseNumberSelect
					id={houseNumberSelectId}
					options={houseNumberOptions}
					value={houseNumberAdditionValue}
					onChange={setHouseNumberAdditionValue}
				/>
			)}

			<div className="postcode-eu-address-lookup-status">
				{isLoading && <Spinner />}
				<LookupError id={lookupErrorId} />
			</div>
		</>
	);
});

export default AddressLookup;
