const { execSync } = require('child_process');
const env = require('./env');

// Run a WP-CLI command against the test site and return its output.
function wp(args, input) {
  return execSync(`${env.wp} ${args}`, {
    cwd: env.root,
    input,
    encoding: 'utf8',
    stdio: ['pipe', 'pipe', 'pipe'],
  }).trim();
}

const userLogin = (scheme) => `tr_ui_${scheme}`;

// Delete a test user and everything it made. `wp user delete` alone only moves
// the user's posts to the trash, where they still count in the PHP tests.
function removeUser(login) {
  let id;

  try { id = wp(`user get ${login} --field=ID`); } catch (e) { return; }

  const posts = wp(`post list --author=${id} --post_type=any --post_status=any,auto-draft,trash,inherit --format=ids`);

  if (posts) wp(`post delete ${posts} --force`);

  wp(`user delete ${login} --yes`);
}

module.exports = { wp, userLogin, removeUser };
