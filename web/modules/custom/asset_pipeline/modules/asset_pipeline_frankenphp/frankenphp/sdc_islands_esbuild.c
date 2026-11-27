#include <php.h>

#include "sdc_islands_esbuild.h"
#include "sdc_islands_esbuild_arginfo.h"

/* Symbols exported by Go (//export). */
#include "_cgo_export.h"

PHP_FUNCTION(sdc_islands_esbuild_transform)
{
	zend_string *source;
	zend_string *options;

	ZEND_PARSE_PARAMETERS_START(2, 2)
		Z_PARAM_STR(source)
		Z_PARAM_STR(options)
	ZEND_PARSE_PARAMETERS_END();

	zend_string *result = go_sdc_islands_esbuild_transform(source, options);
	/* frankenphp.PHPString() returns NULL for an empty Go string. */
	if (result == NULL) {
		RETURN_EMPTY_STRING();
	}
	RETURN_STR(result);
}

zend_module_entry sdc_islands_esbuild_module_entry = {
	STANDARD_MODULE_HEADER,
	"sdc_islands_esbuild",
	ext_functions,
	NULL, /* MINIT */
	NULL, /* MSHUTDOWN */
	NULL, /* RINIT */
	NULL, /* RSHUTDOWN */
	NULL, /* MINFO */
	"0.1.0",
	STANDARD_MODULE_PROPERTIES
};
