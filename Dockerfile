FROM ruby:3.1

COPY . /srv/jekyll
WORKDIR /srv/jekyll

RUN bundle install

CMD bundle exec jekyll build
