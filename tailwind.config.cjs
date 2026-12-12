module.exports = {
    content: ['./*.php', './config/**/*.php', './control/**/*.php', './modules/**/views/*.php', './assets/js/*.js'],
    darkMode: 'class',
    theme: {
        extend: {
            colors: {
                cream: { base: '#EFE7DB', surface: '#F8F3EA', card: '#FAF6EF' },
                navy: { base: '#070B16', surface: '#0E1726', card: '#0F1B2E' },
            },
        },
    },
};
