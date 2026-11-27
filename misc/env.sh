# Configure composer
composer config --global gitlab-oauth.gitlab.ueberbit.de -- "$CI_JOB_TOKEN"

# Configure ssh
[[ -f /.dockerenv ]] && echo -e "Host *\n\tStrictHostKeyChecking no\n\n" > ~/.ssh/config

eval $(ssh-agent -s)

if [ -n "$SSH_PRIVATE_KEY_FILE" ]
then
  ssh-add "$SSH_PRIVATE_KEY_FILE"
fi

if [ -n "$SSH_PRIVATE_KEY" ]
then
  ssh-add <(echo "$SSH_PRIVATE_KEY")
fi
