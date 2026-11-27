/* Hand-written equivalent of gen_stub.php output for sdc_islands_esbuild.stub.php. */
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_sdc_islands_esbuild_transform, 0, 2, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, source, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, options, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_FUNCTION(sdc_islands_esbuild_transform);

static const zend_function_entry ext_functions[] = {
	ZEND_FE(sdc_islands_esbuild_transform, arginfo_sdc_islands_esbuild_transform)
	ZEND_FE_END
};
