// Local testing only: start an Expo app on the web against the local Laravel backend (http://localhost:8000).
// It ignores the app's .env files, which point at the live site, and turns the customer app's mock data off.
// Used by .claude/launch.json ("seller-web-local", "customer-web-local"). Usage: node ../../scripts/run-expo-local.js <port>
const { spawn } = require('child_process');

const port = process.argv[2] || '8084';
const env = { ...process.env, EXPO_NO_DOTENV: '1', EXPO_PUBLIC_API_URL: 'http://localhost:8000', EXPO_PUBLIC_USE_MOCK: 'false' };
const child = spawn('npx', ['expo', 'start', '--web', '--port', port, '--clear'], { env, stdio: 'inherit', shell: true });
child.on('exit', (code) => process.exit(code ?? 0));
