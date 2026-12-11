import ranWordPress from "@rocketsarenostalgic/quality-config/eslint/wordpress";

export default [
	{
		ignores: ["assets/lib/**"],
	},
	...ranWordPress,
	{
		files: [ "assets/**/*.js" ],
		languageOptions: {
			globals: {
				$: "readonly",
				jQuery: "readonly",
			},
		},
		rules: {
			"max-lines": [
				"warn",
				{
					max: 500,
					skipBlankLines: true,
					skipComments: true,
				},
			],
			complexity: [ "warn", 15 ],
			"max-depth": [ "warn", 4 ],
		},
		settings: {
			react: {
				version: "999.999.999",
			},
		},
	},
];
