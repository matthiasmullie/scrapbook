build:
	docker build -t matthiasmullie/scrapbook/site .
	docker run --rm -v $$(pwd)/_site:/srv/jekyll/_site scrapbook/site

serve:
	docker compose up --build
